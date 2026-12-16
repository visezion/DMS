<?php

namespace App\Services\Protection;

use App\Support\Protection\ProtectionProviders;

use Illuminate\Support\Str;

/**
 * Validates and sanitises the optional `protection` object sent by agents (contract section 2).
 *
 * Rules:
 *  - unknown keys are ignored, never rejected;
 *  - only keys that are present are returned, so a partial report cannot erase earlier state
 *    (an explicit null still clears, e.g. `pending: null`);
 *  - a type error in a core field makes the report unusable ("fatal"): the caller keeps the last good state;
 *  - everything else is sanitised/truncated and reported as a non-fatal problem;
 *  - secret-looking keys inside free-form detail objects are redacted;
 *  - the recovery key and the engine events are validated independently of the core state.
 */
class ProtectionReportNormalizer
{
    public const MAX_EVENTS = 100;
    public const MAX_JSON_BYTES = 1048576;
    private const MAX_STRING = 1024;
    private const MAX_MESSAGE = 2000;
    private const MAX_DETAILS_BYTES = 16384;
    private const SECRET_KEY_PATTERN = '/(secret|password|passwd|recovery_key|token|private_key|credential)/i';

    /**
     * @return array{
     *     usable:bool,
     *     problems:list<array{path:string,code:string,fatal:bool}>,
     *     signature:string,
     *     fields:array<string,mixed>,
     *     events:list<array{id:string,raw_id:string,type:string,severity:string,occurred_at:\Carbon\CarbonImmutable,details:?array}>,
     *     recovery_key:?array{key_id:string,secret_b64:string}
     * }
     */
    public function normalize(mixed $raw): array
    {
        $problems = [];
        $fields = [];
        $events = [];
        $recoveryKey = null;

        if (! is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            return $this->result(false, [['path' => '$', 'code' => 'not_an_object', 'fatal' => true]], [], [], null);
        }

        $encoded = json_encode($raw, JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($encoded === false || strlen($encoded) > self::MAX_JSON_BYTES) {
            return $this->result(false, [['path' => '$', 'code' => 'too_large', 'fatal' => true]], [], [], null);
        }

        $knownKeys = [
            'schema', 'collected_at', 'source', 'engine', 'active_provider', 'providers', 'requested_mode',
            'effective_state', 'restart_required', 'pending', 'thaw_restarts_remaining', 'maintenance', 'volumes',
            'overlay', 'exclusions', 'persistent_spaces', 'compatibility', 'recovery_key', 'events', 'errors',
            'state_revision', 'boot',
        ];
        if (array_intersect($knownKeys, array_keys($raw)) === []) {
            return $this->result(false, [['path' => '$', 'code' => 'empty_report', 'fatal' => true]], [], [], null);
        }

        // --- schema -------------------------------------------------------------------------------------
        if (array_key_exists('schema', $raw)) {
            $schema = $this->string($raw['schema'], 64);
            if ($schema !== null && $schema !== ProtectionStatus::SCHEMA_V1) {
                return $this->result(false, [['path' => 'schema', 'code' => 'unsupported_schema', 'fatal' => true]], [], [], null);
            }
            $fields['schema_version'] = $schema ?? ProtectionStatus::SCHEMA_V1;
        }

        if (array_key_exists('collected_at', $raw)) {
            $collected = ProtectionTime::parse($raw['collected_at']);
            if ($collected === null && $raw['collected_at'] !== null) {
                $problems[] = $this->problem('collected_at', 'invalid_timestamp');
            }
            $fields['collected_at'] = $collected;
        }

        if (array_key_exists('source', $raw)) {
            $source = $this->string($raw['source'], 32);
            $fields['source'] = $source !== null ? strtolower($source) : null;
        }

        // --- engine (core) ------------------------------------------------------------------------------
        if (array_key_exists('engine', $raw)) {
            if (! $this->isObject($raw['engine'])) {
                $problems[] = $this->problem('engine', 'not_an_object', true);
            } else {
                $engine = $raw['engine'];
                $fields['engine'] = [
                    'installed' => $this->bool($engine['installed'] ?? null),
                    'reachable' => $this->bool($engine['reachable'] ?? null),
                    'version' => $this->string($engine['version'] ?? null, 64),
                    'api_version' => $this->int($engine['api_version'] ?? null),
                    'install_id' => $this->string($engine['install_id'] ?? null, 64),
                    'operating_mode' => $this->string($engine['operating_mode'] ?? null, 32),
                ];
            }
        }

        if (array_key_exists('active_provider', $raw)) {
            $provider = $this->string($raw['active_provider'], 32);
            $fields['active_provider'] = $provider !== null ? strtolower($provider) : null;
        }

        // --- providers (core) ---------------------------------------------------------------------------
        if (array_key_exists('providers', $raw)) {
            if (! $this->isList($raw['providers'])) {
                $problems[] = $this->problem('providers', 'not_a_list', true);
            } else {
                $providers = [];
                foreach (array_slice($raw['providers'], 0, 16) as $index => $provider) {
                    $id = $this->isObject($provider) ? $this->string($provider['id'] ?? null, 32) : null;
                    if ($id === null) {
                        $problems[] = $this->problem("providers.$index", 'invalid_entry');
                        continue;
                    }
                    $providers[] = [
                        'id' => strtolower($id),
                        'available' => $this->bool($provider['available'] ?? null),
                        'reason' => $this->string($provider['reason'] ?? null, 64),
                        'details' => $this->providerDetails(strtolower($id), $this->object($provider['details'] ?? null)),
                    ];
                }
                $fields['providers'] = $providers;
            }
        }

        // --- mode / state (core) ------------------------------------------------------------------------
        if (array_key_exists('requested_mode', $raw)) {
            if ($raw['requested_mode'] !== null && ! is_string($raw['requested_mode'])) {
                $problems[] = $this->problem('requested_mode', 'wrong_type', true);
            } else {
                $mode = $this->string($raw['requested_mode'], 32);
                $fields['requested_mode'] = $mode !== null ? strtolower($mode) : null;
            }
        }

        if (array_key_exists('effective_state', $raw)) {
            if ($raw['effective_state'] !== null && ! is_string($raw['effective_state'])) {
                $problems[] = $this->problem('effective_state', 'wrong_type', true);
            } else {
                $state = $raw['effective_state'] === null ? null : strtolower(trim($raw['effective_state']));
                if ($state !== null && ! in_array($state, ProtectionStatus::EFFECTIVE_STATES, true)) {
                    // Forward compatibility: a state this server does not know is treated as unknown.
                    $problems[] = $this->problem('effective_state', 'unknown_value');
                    $state = 'unknown';
                }
                $fields['effective_state'] = $state ?? 'unknown';
            }
        }

        if (array_key_exists('restart_required', $raw)) {
            if (! is_bool($raw['restart_required'])) {
                $problems[] = $this->problem('restart_required', 'wrong_type', true);
            } else {
                $fields['restart_required'] = $raw['restart_required'];
            }
        }

        if (array_key_exists('pending', $raw)) {
            if ($raw['pending'] !== null && ! $this->isObject($raw['pending'])) {
                $problems[] = $this->problem('pending', 'not_an_object');
            } else {
                $fields['pending'] = $raw['pending'] === null ? null : [
                    'mode' => $this->string($raw['pending']['mode'] ?? null, 32),
                    'reason' => $this->string($raw['pending']['reason'] ?? null, 500),
                ];
            }
        }

        if (array_key_exists('thaw_restarts_remaining', $raw)) {
            $remaining = $this->int($raw['thaw_restarts_remaining']);
            if ($remaining === null && $raw['thaw_restarts_remaining'] !== null) {
                $problems[] = $this->problem('thaw_restarts_remaining', 'wrong_type');
            }
            $fields['thaw_restarts_remaining'] = $remaining;
        }

        // --- maintenance (core) -------------------------------------------------------------------------
        if (array_key_exists('maintenance', $raw)) {
            if ($raw['maintenance'] !== null && ! $this->isObject($raw['maintenance'])) {
                $problems[] = $this->problem('maintenance', 'not_an_object', true);
            } elseif ($raw['maintenance'] === null) {
                $fields['maintenance'] = null;
            } else {
                $m = $raw['maintenance'];
                $phase = $this->string($m['phase'] ?? null, 32);
                $fields['maintenance'] = [
                    'id' => $this->string($m['id'] ?? null, 64),
                    'phase' => $phase !== null ? strtolower($phase) : null,
                    'started_at' => ProtectionTime::iso(ProtectionTime::parse($m['started_at'] ?? null)),
                    'deadline_at' => ProtectionTime::iso(ProtectionTime::parse($m['deadline_at'] ?? null)),
                    'tasks_total' => $this->int($m['tasks_total'] ?? null),
                    'tasks_completed' => $this->int($m['tasks_completed'] ?? null),
                    'last_error' => $this->string($m['last_error'] ?? null, self::MAX_MESSAGE),
                ];
            }
        }

        // --- volumes (core) -----------------------------------------------------------------------------
        if (array_key_exists('volumes', $raw)) {
            if (! $this->isList($raw['volumes'])) {
                $problems[] = $this->problem('volumes', 'not_a_list', true);
            } else {
                $volumes = [];
                foreach (array_slice($raw['volumes'], 0, 64) as $index => $volume) {
                    $name = $this->isObject($volume) ? $this->string($volume['volume'] ?? null, 32) : null;
                    if ($name === null) {
                        $problems[] = $this->problem("volumes.$index", 'invalid_entry');
                        continue;
                    }
                    $volumes[] = [
                        'volume' => $name,
                        'protected_current' => $this->bool($volume['protected_current'] ?? null),
                        'protected_next' => $this->bool($volume['protected_next'] ?? null),
                        'filesystem' => $this->string($volume['filesystem'] ?? null, 32),
                        'size_bytes' => $this->int($volume['size_bytes'] ?? null),
                        'free_bytes' => $this->int($volume['free_bytes'] ?? null),
                    ] + $this->driverVolumeFields($volume);
                }
                $fields['volumes'] = $volumes;
            }
        }

        // --- overlay (core) -----------------------------------------------------------------------------
        if (array_key_exists('overlay', $raw)) {
            if ($raw['overlay'] !== null && ! $this->isObject($raw['overlay'])) {
                $problems[] = $this->problem('overlay', 'not_an_object', true);
            } elseif ($raw['overlay'] === null) {
                $fields['overlay'] = null;
            } else {
                $o = $raw['overlay'];
                $status = $this->string($o['status'] ?? null, 16);
                $status = $status !== null ? strtolower($status) : null;
                if ($status !== null && ! in_array($status, ProtectionStatus::OVERLAY_STATUSES, true)) {
                    $problems[] = $this->problem('overlay.status', 'unknown_value');
                    $status = 'unknown';
                }
                $fields['overlay'] = [
                    'type' => $this->string($o['type'] ?? null, 16),
                    'max_size_mb' => $this->float($o['max_size_mb'] ?? null),
                    'used_mb' => $this->float($o['used_mb'] ?? null),
                    'available_mb' => $this->float($o['available_mb'] ?? null),
                    'warning_threshold_mb' => $this->float($o['warning_threshold_mb'] ?? null),
                    'critical_threshold_mb' => $this->float($o['critical_threshold_mb'] ?? null),
                    'status' => $status ?? 'unknown',
                ];
            }
        }

        // --- auxiliary structures -----------------------------------------------------------------------
        if (array_key_exists('exclusions', $raw)) {
            if ($raw['exclusions'] !== null && ! $this->isObject($raw['exclusions'])) {
                $problems[] = $this->problem('exclusions', 'not_an_object');
            } else {
                $ex = is_array($raw['exclusions']) ? $raw['exclusions'] : [];
                $fields['exclusions'] = [
                    'files' => $this->stringList($ex['files'] ?? [], 500, 1024),
                    'registry' => $this->stringList($ex['registry'] ?? [], 500, 1024),
                ];
            }
        }

        if (array_key_exists('persistent_spaces', $raw)) {
            if (! $this->isList($raw['persistent_spaces'])) {
                $problems[] = $this->problem('persistent_spaces', 'not_a_list');
            } else {
                $spaces = [];
                foreach (array_slice($raw['persistent_spaces'], 0, 64) as $index => $space) {
                    $id = $this->isObject($space) ? $this->string($space['id'] ?? null, 64) : null;
                    if ($id === null) {
                        $problems[] = $this->problem("persistent_spaces.$index", 'invalid_entry');
                        continue;
                    }
                    $status = $this->string($space['status'] ?? null, 16);
                    $spaces[] = [
                        'id' => $id,
                        'label' => $this->string($space['label'] ?? null, 128),
                        'drive_letter' => $this->string($space['drive_letter'] ?? null, 8),
                        'size_mb' => $this->float($space['size_mb'] ?? null),
                        'hidden' => $this->bool($space['hidden'] ?? null),
                        'status' => $status !== null ? strtolower($status) : null,
                        // Phase 6: the volume that hosts the space and whether it is the engine's own state space.
                        'host_volume' => $this->hostVolume($space['host_volume'] ?? null),
                        'kind' => $this->spaceKind($space['kind'] ?? null),
                    ];
                }
                $fields['persistent_spaces'] = $spaces;
            }
        }

        if (array_key_exists('boot', $raw)) {
            if ($raw['boot'] !== null && ! $this->isObject($raw['boot'])) {
                $problems[] = $this->problem('boot', 'not_an_object');
            } else {
                $fields['boot'] = $raw['boot'] === null ? null : $this->boot($raw['boot']);
            }
        }

        if (array_key_exists('compatibility', $raw)) {
            if ($raw['compatibility'] !== null && ! $this->isObject($raw['compatibility'])) {
                $problems[] = $this->problem('compatibility', 'not_an_object');
            } elseif ($raw['compatibility'] === null) {
                $fields['compatibility'] = null;
            } else {
                $c = $raw['compatibility'];
                $bitlocker = [];
                if ($this->isObject($c['bitlocker'] ?? null)) {
                    foreach (array_slice($c['bitlocker'], 0, 32, true) as $drive => $state) {
                        $bitlocker[$this->string((string) $drive, 16) ?? '?'] = $this->string($state, 32);
                    }
                }
                $fields['compatibility'] = [
                    'os_caption' => $this->string($c['os_caption'] ?? null, 255),
                    'edition_id' => $this->string($c['edition_id'] ?? null, 64),
                    'build' => $this->string($c['build'] ?? null, 32),
                    'architecture' => $this->string($c['architecture'] ?? null, 32),
                    'firmware' => $this->string($c['firmware'] ?? null, 32),
                    'secure_boot' => $this->bool($c['secure_boot'] ?? null),
                    'bitlocker' => $bitlocker,
                    'fast_startup_enabled' => $this->bool($c['fast_startup_enabled'] ?? null),
                    'hibernation_enabled' => $this->bool($c['hibernation_enabled'] ?? null),
                    'domain_joined' => $this->bool($c['domain_joined'] ?? null),
                ];
            }
        }

        // --- errors (core) ------------------------------------------------------------------------------
        if (array_key_exists('errors', $raw)) {
            if (! $this->isList($raw['errors'])) {
                $problems[] = $this->problem('errors', 'not_a_list', true);
            } else {
                $errors = [];
                foreach (array_slice($raw['errors'], 0, 50) as $index => $error) {
                    $code = $this->isObject($error) ? $this->string($error['code'] ?? null, 64) : null;
                    if ($code === null) {
                        $problems[] = $this->problem("errors.$index", 'invalid_entry');
                        continue;
                    }
                    $severity = strtolower((string) $this->string($error['severity'] ?? null, 16));
                    $errors[] = [
                        'code' => $code,
                        'message' => $this->string($error['message'] ?? null, self::MAX_MESSAGE),
                        'severity' => in_array($severity, ['warning', 'critical'], true) ? $severity : 'warning',
                    ];
                }
                $fields['errors'] = $errors;
            }
        }

        if (array_key_exists('state_revision', $raw)) {
            $revision = $this->int($raw['state_revision']);
            $fields['state_revision'] = $revision !== null && $revision >= 0 ? $revision : null;
        }

        // --- recovery key (independent of core validity) ------------------------------------------------
        if (array_key_exists('recovery_key', $raw) && $raw['recovery_key'] !== null) {
            $recoveryKey = $this->recoveryKey($raw['recovery_key']);
            if ($recoveryKey === null) {
                // Never include any part of the submitted value in the problem.
                $problems[] = $this->problem('recovery_key', 'invalid');
            }
        }

        // --- events (independent of core validity) ------------------------------------------------------
        if (array_key_exists('events', $raw)) {
            [$events, $eventProblems] = $this->normalizeEvents($raw['events']);
            $problems = array_merge($problems, $eventProblems);
        }

        $fatal = collect($problems)->contains(fn (array $p) => $p['fatal']);

        return $this->result(! $fatal, $problems, $fatal ? [] : $fields, $events, $recoveryKey);
    }

    /**
     * Validates a list of engine events (also used for the events returned by diagnostics jobs).
     *
     * @return array{0:list<array{id:string,raw_id:string,type:string,severity:string,occurred_at:\Carbon\CarbonImmutable,details:?array}>,1:list<array{path:string,code:string,fatal:bool}>}
     */
    public function normalizeEvents(mixed $rawEvents): array
    {
        $events = [];
        $problems = [];

        if (! $this->isList($rawEvents)) {
            return [[], [$this->problem('events', 'not_a_list')]];
        }

        if (count($rawEvents) > self::MAX_EVENTS) {
            $problems[] = $this->problem('events', 'too_many');
        }
        foreach (array_slice($rawEvents, 0, self::MAX_EVENTS) as $index => $event) {
            $normalized = $this->event($event);
            if ($normalized === null) {
                $problems[] = $this->problem("events.$index", 'invalid_entry');
                continue;
            }
            $events[] = $normalized;
        }

        return [$events, $problems];
    }

    /**
     * Optional native-driver facts of one volume entry (Phase 5). Only keys the engine actually sent are kept, so
     * UWF reports are stored exactly as before. Unknown enum values degrade to null/"unknown", never to a
     * protected-looking value.
     *
     * @param  array<string,mixed>  $volume
     * @return array<string,mixed>
     */
    private function driverVolumeFields(array $volume): array
    {
        $out = [];

        if (array_key_exists('instance_id', $volume)) {
            $out['instance_id'] = $this->string($volume['instance_id'], 128);
        }
        if (array_key_exists('driver_state', $volume)) {
            $state = $this->string($volume['driver_state'], 32);
            $state = $state !== null ? strtolower($state) : null;
            $out['driver_state'] = $state !== null && in_array($state, ProtectionStatus::DRIVER_STATES, true) ? $state : null;
        }
        foreach (['overlay_max_mb', 'overlay_used_mb'] as $key) {
            if (array_key_exists($key, $volume)) {
                $number = $this->float($volume[$key]);
                $out[$key] = $number !== null && $number >= 0 ? $number : null;
            }
        }
        if (array_key_exists('overlay_status', $volume)) {
            $status = $this->string($volume['overlay_status'], 16);
            $status = $status !== null ? strtolower($status) : null;
            $out['overlay_status'] = $status !== null && in_array($status, ProtectionStatus::OVERLAY_STATUSES, true) ? $status : ($status === null ? null : 'unknown');
        }
        foreach (['writes_redirected', 'writes_failed', 'reads_served'] as $key) {
            if (array_key_exists($key, $volume)) {
                $count = $this->int($volume[$key]);
                $out[$key] = $count !== null && $count >= 0 ? $count : null;
            }
        }
        if (array_key_exists('last_error', $volume)) {
            $out['last_error'] = $this->string($volume['last_error'], 64);
        }

        // Phase 6 (protocol 3): all optional; unknown enum values degrade to null, never to a protected-looking value.
        foreach (['is_system', 'overlay_encrypted', 'layout_valid'] as $key) {
            if (array_key_exists($key, $volume)) {
                $out[$key] = $this->bool($volume[$key]);
            }
        }
        foreach (['overlay_type' => ProtectionStatus::OVERLAY_TYPES, 'session_mode' => ProtectionStatus::SESSION_MODES, 'next_mode' => ProtectionStatus::SESSION_MODES, 'control_status' => ProtectionStatus::CONTROL_STATUSES] as $key => $allowed) {
            if (array_key_exists($key, $volume)) {
                $value = $this->string($volume[$key], 32);
                $value = $value !== null ? strtolower($value) : null;
                $out[$key] = $value !== null && in_array($value, $allowed, true) ? $value : null;
            }
        }
        if (array_key_exists('thaw_restarts_remaining', $volume)) {
            $count = $this->int($volume['thaw_restarts_remaining']);
            $out['thaw_restarts_remaining'] = $count !== null && $count >= 0 ? $count : null;
        }
        if (array_key_exists('pass_through_mb', $volume)) {
            $number = $this->float($volume['pass_through_mb']);
            $out['pass_through_mb'] = $number !== null && $number >= 0 ? $number : null;
        }

        return $out;
    }

    /**
     * The native provider's `details` get typed, bounded fields (Phase 5) on top of the generic redacted object, so
     * the pages and API can rely on the types. Other providers' details are returned unchanged.
     *
     * @param  array<string,mixed>|null  $details
     * @return array<string,mixed>|null
     */
    private function providerDetails(string $providerId, ?array $details): ?array
    {
        if ($details === null) {
            return $details;
        }
        if ($providerId === ProtectionProviders::VHDX) {
            return $this->vhdxProviderDetails($details);
        }
        if ($providerId !== ProtectionProviders::NATIVE) {
            return $details;
        }

        foreach (['implemented', 'driver_service_present', 'driver_package_bundled', 'test_signing', 'system_volume_supported'] as $key) {
            if (array_key_exists($key, $details)) {
                $details[$key] = $this->bool($details[$key]);
            }
        }
        foreach (['protocol_version', 'attached_volumes', 'attach_failures'] as $key) {
            if (array_key_exists($key, $details)) {
                $number = $this->int($details[$key]);
                $details[$key] = $number !== null && $number >= 0 ? $number : null;
            }
        }
        if (array_key_exists('driver_version', $details)) {
            $details['driver_version'] = $this->string($details['driver_version'], 64);
        }
        if (array_key_exists('control_device', $details)) {
            $control = $this->string($details['control_device'], 32);
            $control = $control !== null ? strtolower($control) : null;
            $details['control_device'] = $control !== null && in_array($control, ProtectionStatus::CONTROL_DEVICE_STATES, true) ? $control : ($control === null ? null : 'error');
        }
        foreach (['capabilities', 'overlay_types'] as $key) {
            if (array_key_exists($key, $details)) {
                $details[$key] = $this->stringList($details[$key], 16, 64);
            }
        }
        if (array_key_exists('boot_start', $details)) {
            $details['boot_start'] = $this->bool($details['boot_start']);
        }
        if (array_key_exists('system_volume_readiness', $details)) {
            $readiness = $this->isObject($details['system_volume_readiness']) ? $details['system_volume_readiness'] : null;
            if ($readiness !== null) {
                $typed = [];
                foreach (ProtectionStatus::READINESS_KEYS as $key) {
                    $typed[$key] = $this->bool($readiness[$key] ?? null);
                }
                $readiness = $typed;
            }
            $details['system_volume_readiness'] = $readiness;
        }
        if (array_key_exists('state_space', $details)) {
            $space = $this->isObject($details['state_space']) ? $details['state_space'] : null;
            if ($space === null) {
                $details['state_space'] = null;
            } else {
                $status = $this->string($space['status'] ?? null, 16);
                $status = $status !== null ? strtolower($status) : null;
                $size = $this->float($space['size_mb'] ?? null);
                $details['state_space'] = [
                    'status' => $status !== null && in_array($status, ProtectionStatus::SPACE_STATUSES, true) ? $status : null,
                    'size_mb' => $size !== null && $size >= 0 ? $size : null,
                ];
            }
        }

        return $details;
    }

    /**
     * Typed `details` of the `vhdx` provider (DMS Native Protection, experimental), draft contract v0 section 2.
     *
     * @param  array<string,mixed>  $details
     * @return array<string,mixed>
     */
    private function vhdxProviderDetails(array $details): array
    {
        foreach (['implemented', 'native_boot', 'bitlocker_compatible'] as $key) {
            if (array_key_exists($key, $details)) {
                $details[$key] = $this->bool($details[$key]);
            }
        }
        if (array_key_exists('display_name', $details)) {
            $details['display_name'] = $this->string($details['display_name'], 64);
        }
        if (array_key_exists('stability', $details)) {
            $stability = $this->string($details['stability'], 16);
            $stability = $stability !== null ? strtolower($stability) : null;
            $details['stability'] = $stability !== null && in_array($stability, ['production', 'experimental', 'research'], true) ? $stability : null;
        }
        if (array_key_exists('host_volume', $details)) {
            $details['host_volume'] = $this->hostVolume($details['host_volume']);
        }

        return $details;
    }

    /**
     * The `boot` object of the `vhdx` provider (draft contract v0 section 2). Bounded and typed; unknown enum values degrade to
     * "unknown" or null, never to a protected-looking value.
     *
     * @param  array<string,mixed>  $boot
     * @return array<string,mixed>
     */
    private function boot(array $boot): array
    {
        $enum = function (mixed $value, array $allowed, ?string $fallback) {
            $text = $this->string($value, 32);
            $text = $text !== null ? strtolower($text) : null;

            return $text !== null && in_array($text, $allowed, true) ? $text : $fallback;
        };
        $mb = function (mixed $value) {
            $number = $this->float($value);

            return $number !== null && $number >= 0 ? $number : null;
        };
        $time = function (mixed $value) {
            $parsed = ProtectionTime::parse($value);

            return $parsed !== null ? ProtectionTime::iso($parsed) : null;
        };
        $version = function (mixed $value) {
            $number = $this->int($value);

            return $number !== null && $number >= 0 ? $number : null;
        };
        // thaw and transition are the maintenance slots of engine 0.4+; they were folded into "unknown" (seen on CIU in a thaw session).
        $locations = ['child_a', 'child_b', 'base', 'thaw', 'transition'];
        $provider = $this->string($boot['provider'] ?? null, 32);

        $out = [
            'provider' => $provider !== null ? strtolower($provider) : null,
            'booted_from' => $enum($boot['booted_from'] ?? null, array_merge($locations, ['other', 'unknown']), 'unknown'),
            'session' => $enum($boot['session'] ?? null, ['frozen', 'thawed', 'unknown'], 'unknown'),
            'next_boot' => $enum($boot['next_boot'] ?? null, array_merge($locations, ['unknown']), 'unknown'),
            'next_child_ready' => $this->bool($boot['next_child_ready'] ?? null),
            'host_free_mb' => $mb($boot['host_free_mb'] ?? null),
            'child_used_mb' => $mb($boot['child_used_mb'] ?? null),
            'baseline' => null,
            'baselines' => [],
            'boot_entries' => null,
            'rotation' => null,
            'integrity' => null,
        ];

        // Additive field of newer engines: true when a frozen session started in a child that an earlier session already used. Absent when unknown.
        $reused = $this->bool($boot['child_reused'] ?? null);
        if ($reused !== null) {
            $out['child_reused'] = $reused;
        }

        if ($this->isObject($boot['baseline'] ?? null)) {
            $b = $boot['baseline'];
            $out['baseline'] = [
                'version' => $version($b['version'] ?? null),
                'created_at' => $time($b['created_at'] ?? null),
                'size_mb' => $mb($b['size_mb'] ?? null),
                'identifier' => $this->string($b['identifier'] ?? null, 64),
            ];
        }
        if ($this->isList($boot['baselines'] ?? null)) {
            foreach (array_slice($boot['baselines'], 0, 16) as $entry) {
                if (! $this->isObject($entry)) {
                    continue;
                }
                $out['baselines'][] = [
                    'version' => $version($entry['version'] ?? null),
                    'created_at' => $time($entry['created_at'] ?? null),
                    'size_mb' => $mb($entry['size_mb'] ?? null),
                    'current' => $this->bool($entry['current'] ?? null),
                ];
            }
        }
        if ($this->isObject($boot['boot_entries'] ?? null)) {
            $e = $boot['boot_entries'];
            // Engine 0.4+ reports frozen, thaw and transition entries; baseline is the pre-0.4 shape, kept for older engines.
            $out['boot_entries'] = [
                'frozen' => $this->string($e['frozen'] ?? null, 64),
                'thaw' => $this->string($e['thaw'] ?? null, 64),
                'transition' => $this->string($e['transition'] ?? null, 64),
                'baseline' => $this->string($e['baseline'] ?? null, 64),
                'default' => $enum($e['default'] ?? null, ['frozen', 'thaw', 'transition', 'baseline', 'other'], null),
                'consistent' => $this->bool($e['consistent'] ?? null),
            ];
        }
        if ($this->isObject($boot['rotation'] ?? null)) {
            $r = $boot['rotation'];
            $duration = $this->int($r['duration_ms'] ?? null);
            $out['rotation'] = [
                'last_at' => $time($r['last_at'] ?? null),
                'duration_ms' => $duration !== null && $duration >= 0 ? $duration : null,
                'error' => $this->string($r['error'] ?? null, 64),
            ];
        }
        if ($this->isObject($boot['integrity'] ?? null)) {
            $i = $boot['integrity'];
            $out['integrity'] = [
                'baseline_unchanged_since_freeze' => $this->bool($i['baseline_unchanged_since_freeze'] ?? null),
                'boot_configuration_expected' => $this->bool($i['boot_configuration_expected'] ?? null),
            ];
        }

        return $out;
    }

    /**
     * @param  list<array{path:string,code:string,fatal:bool}>  $problems
     */
    private function result(bool $usable, array $problems, array $fields, array $events, ?array $recoveryKey): array
    {
        $signature = sha1(collect($problems)->map(fn (array $p) => $p['path'].':'.$p['code'])->sort()->implode('|'));

        return [
            'usable' => $usable,
            'problems' => array_values($problems),
            'signature' => $signature,
            'fields' => $fields,
            'events' => $events,
            'recovery_key' => $recoveryKey,
        ];
    }

    /**
     * @return array{id:string,raw_id:string,type:string,severity:string,occurred_at:\Carbon\CarbonImmutable,details:?array}|null
     */
    private function event(mixed $event): ?array
    {
        if (! $this->isObject($event)) {
            return null;
        }

        $id = $this->string($event['id'] ?? null, 64);
        $type = $this->string($event['type'] ?? null, 64);
        if ($id === null || ! Str::isUuid($id) || $type === null) {
            return null;
        }

        $severity = strtolower((string) $this->string($event['severity'] ?? null, 16));
        $details = $this->object($event['details'] ?? null);
        if ($details !== null && strlen((string) json_encode($details)) > self::MAX_DETAILS_BYTES) {
            $details = ['truncated' => true];
        }

        return [
            'id' => strtolower($id),
            'raw_id' => $id,
            'type' => $type,
            'severity' => in_array($severity, ProtectionStatus::SEVERITIES, true) ? $severity : 'info',
            'occurred_at' => ProtectionTime::parse($event['occurred_at'] ?? null) ?? ProtectionTime::now(),
            'details' => $details,
        ];
    }

    /**
     * @return array{key_id:string,secret_b64:string}|null
     */
    private function recoveryKey(mixed $value): ?array
    {
        if (! $this->isObject($value)) {
            return null;
        }

        $keyId = $value['key_id'] ?? null;
        $secret = $value['secret_b64'] ?? null;
        if (! is_string($keyId) || trim($keyId) === '' || strlen($keyId) > 128 || ! is_string($secret)) {
            return null;
        }

        $decoded = base64_decode($secret, true);
        if ($decoded === false || strlen($decoded) !== 32) {
            return null;
        }

        return ['key_id' => trim($keyId), 'secret_b64' => $secret];
    }

    private function problem(string $path, string $code, bool $fatal = false): array
    {
        return ['path' => $path, 'code' => $code, 'fatal' => $fatal];
    }

    private function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }

    private function isList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value);
    }

    private function string(mixed $value, int $max = self::MAX_STRING): ?string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }

        return mb_substr($value, 0, $max);
    }

    private function hostVolume(mixed $value): ?string
    {
        $string = $this->string($value, 8);

        return $string !== null && preg_match('/^[A-Za-z]:?$/', $string) === 1 ? strtoupper($string[0]).':' : null;
    }

    private function spaceKind(mixed $value): ?string
    {
        $string = $this->string($value, 16);
        $string = $string !== null ? strtolower($string) : null;

        return in_array($string, ['user', 'state'], true) ? $string : null;
    }

    private function bool(mixed $value): ?bool
    {
        return is_bool($value) ? $value : null;
    }

    private function int(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && floor($value) === $value && abs($value) < 9.0e18) {
            return (int) $value;
        }
        if (is_string($value) && preg_match('/^-?\d{1,18}$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    private function float(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? (float) $value : null;
        }
        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value, int $maxItems, int $maxLength): array
    {
        if (! $this->isList($value)) {
            return [];
        }

        $items = [];
        foreach (array_slice($value, 0, $maxItems) as $item) {
            $string = $this->string($item, $maxLength);
            if ($string !== null) {
                $items[] = $string;
            }
        }

        return $items;
    }

    /**
     * Free-form object with secrets redacted and bounded depth.
     */
    private function object(mixed $value): ?array
    {
        if (! $this->isObject($value)) {
            return null;
        }

        return $this->redact($value, 0);
    }

    private function redact(array $value, int $depth): array
    {
        $clean = [];
        $count = 0;
        foreach ($value as $key => $item) {
            if (++$count > 100) {
                break;
            }
            $key = is_string($key) ? mb_substr($key, 0, 128) : $key;
            if (is_string($key) && preg_match(self::SECRET_KEY_PATTERN, $key) === 1) {
                $clean[$key] = '[redacted]';
                continue;
            }
            if (is_array($item)) {
                $clean[$key] = $depth >= 4 ? '[truncated]' : $this->redact($item, $depth + 1);
            } elseif (is_string($item)) {
                $clean[$key] = mb_substr($item, 0, self::MAX_MESSAGE);
            } elseif (is_scalar($item) || $item === null) {
                $clean[$key] = $item;
            }
        }

        return $clean;
    }
}
