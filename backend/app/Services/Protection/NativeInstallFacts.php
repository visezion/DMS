<?php

namespace App\Services\Protection;

use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEvent;

/**
 * Facts about installing DMS Native Protection (`vhdx`, experimental) on one PC, derived from what is already stored:
 *
 *  - the result of the latest `native_preflight` command (`result_summary.native`: checks, can_convert, estimate),
 *  - the latest `native_install` / `native_uninstall` / `native_boot_once` commands and their approvals,
 *  - install progress: the newest `native_install_progress` engine event since the install command was created, or the
 *    progress the running job result carried (`result_summary.native.progress`),
 *  - whether the device already reports a vhdx layout.
 *
 * Nothing is stored in new tables: the commands and events are the durable record, so a page reload (or polling the API)
 * always shows the same thing. The same rules gate `native_install` in ProtectionCommandService, so the page and the
 * service cannot disagree about when an install is allowed.
 */
final class NativeInstallFacts
{
    /** A preflight older than this no longer counts: the disk, BitLocker or pending updates may have changed. */
    public const PREFLIGHT_MAX_AGE_HOURS = 24;

    public const PROGRESS_EVENT = 'native_install_progress';

    /** No progress event for this long while the install runs: the PC may be stuck, off, or the install may be waiting on something. */
    public const PROGRESS_STALE_MINUTES = 15;

    public const CHECK_STATUSES = ['pass', 'warn', 'fail'];

    private const MAX_CHECKS = 40;

    /** Command statuses that mean "an install is on its way or running". */
    private const ACTIVE_INSTALL = [
        ProtectionCommand::STATUS_PENDING_APPROVAL,
        ProtectionCommand::STATUS_QUEUED,
        ProtectionCommand::STATUS_SENT,
        ProtectionCommand::STATUS_ACKED,
        ProtectionCommand::STATUS_RUNNING,
    ];

    /**
     * True when the stored report says Windows runs from, or has, the DMS native layout. A provider list entry alone is not
     * a layout (every device with a new engine lists the provider).
     */
    public static function layoutPresent(?DeviceProtectionState $state): bool
    {
        if ($state === null) {
            return false;
        }
        $facts = VhdxProviderFacts::summarize($state->active_provider, $state->providers, $state->boot, $state->errors, $state->desired_config);

        return $facts['active'] || $facts['has_boot'] || $facts['native_boot'] === true;
    }

    /** The first engine whose convert empties MountedDevices and refuses to run inside a protected session (E-lab-5). */
    public const MIN_INSTALL_ENGINE_VERSION = '0.6.5';

    /** Compares the numeric part only: "0.6.3-preview" counts as 0.6.3. */
    public static function engineCanInstall(?string $version): bool
    {
        if ($version === null || ! preg_match('/^\d+(\.\d+)*/', $version, $m)) {
            return false;
        }

        return version_compare($m[0], self::MIN_INSTALL_ENGINE_VERSION, '>=');
    }

    /**
     * Why `native_install` must not be created for the device right now, or null when it may be.
     *
     * @param  array<string,mixed>|null  $params  the install params; an identical open command is a replay, not a conflict
     * @return array{0:string,1:string}|null [code, plain-language reason]
     */
    public static function installBlock(Device $device, ?DeviceProtectionState $state, ?array $params = null): ?array
    {
        if (self::layoutPresent($state)) {
            return ['native_layout_present', 'This PC already reports a DMS Native Protection layout. Uninstall it first if you want to install again.'];
        }

        // Another provider already protects this PC. With Microsoft UWF on, everything the install writes (the capture, the boot entry) lands
        // in the UWF overlay and is thrown away at the next restart, and the engine's own pre-flight does not look at UWF.
        $active = $state?->active_provider;
        if (in_array($active, [\App\Support\Protection\ProtectionProviders::UWF, \App\Support\Protection\ProtectionProviders::NATIVE], true)) {
            return ['other_provider_active', $active === \App\Support\Protection\ProtectionProviders::UWF
                ? 'Microsoft UWF already protects this PC. Remove its UWF policy and turn UWF off first; DMS Native Protection cannot be installed while UWF is on.'
                : 'The DMS native driver already protects this PC. Turn it off first; DMS Native Protection cannot be installed while another protection type is on.'];
        }

        if ($state?->engine_installed !== false && ! self::engineCanInstall($state?->engine_version)) {
            return ['native_engine_outdated', 'This PC has engine '.($state?->engine_version ?? 'of an unknown version').'. Engines before '.self::MIN_INSTALL_ENGINE_VERSION
                .' start the protected Windows with the wrong drive letter, so sign-in loops (lab finding E-lab-5). Update the engine first.'];
        }

        $preflight = self::preflight($device->id);
        $block = match ($preflight['state']) {
            'none', 'running' => ['preflight_missing', 'Check this PC first: no finished pre-flight result is stored for it.'],
            'failed' => ['preflight_failed', $preflight['message'] ?? 'The last pre-flight check of this PC failed. Fix what it names and run it again.'],
            'stale' => ['preflight_stale', 'The last pre-flight check is older than '.self::PREFLIGHT_MAX_AGE_HOURS.' hours. Run it again.'],
            default => null,
        };
        if ($block !== null) {
            return $block;
        }

        $open = ProtectionCommand::query()
            ->where('device_id', $device->id)
            ->where('action', ProtectionActionCatalog::NATIVE_INSTALL)
            ->whereIn('status', self::ACTIVE_INSTALL)
            ->get();
        foreach ($open as $command) {
            if ($params === null || self::canonical($command->params) !== self::canonical($params)) {
                return ['native_install_in_progress', 'An install is already waiting for approval or running on this PC.'];
            }
        }

        return null;
    }

    /**
     * Why uninstall / recovery boot cannot be created (the PC does not report a layout), or null.
     *
     * @return array{0:string,1:string}|null
     */
    public static function layoutRequiredBlock(?DeviceProtectionState $state): ?array
    {
        return self::layoutPresent($state)
            ? null
            : ['native_layout_missing', 'This PC does not report a DMS Native Protection layout, so there is nothing to do here.'];
    }

    /**
     * The latest finished pre-flight of a device.
     *
     * @return array<string,mixed>
     */
    public static function preflight(string $deviceId): array
    {
        $base = ProtectionCommand::query()->where('device_id', $deviceId)->where('action', ProtectionActionCatalog::NATIVE_PREFLIGHT);

        $running = (clone $base)->whereIn('status', [ProtectionCommand::STATUS_QUEUED, ProtectionCommand::STATUS_SENT, ProtectionCommand::STATUS_ACKED, ProtectionCommand::STATUS_RUNNING])
            ->orderByDesc('created_at')->first();
        $last = (clone $base)->whereIn('status', [ProtectionCommand::STATUS_SUCCEEDED, ProtectionCommand::STATUS_FAILED])
            ->orderByDesc('finished_at')->orderByDesc('created_at')->first();

        $out = [
            'state' => 'none',
            'checking' => $running !== null,
            'command_id' => $last?->id,
            'checked_at' => $last?->finished_at !== null ? ProtectionTime::iso($last->finished_at) : null,
            'checks' => [],
            'can_convert' => false,
            'estimate' => null,
            'counts' => ['pass' => 0, 'warn' => 0, 'fail' => 0],
            'message' => null,
            'error_code' => null,
        ];
        if ($last === null) {
            return $out;
        }

        $summary = is_array($last->result_summary) ? $last->result_summary : [];
        $native = is_array($summary['native'] ?? null) ? $summary['native'] : [];
        $out['checks'] = array_values(array_filter((array) ($native['checks'] ?? []), 'is_array'));
        $out['estimate'] = is_array($native['estimate'] ?? null) ? $native['estimate'] : null;
        foreach ($out['checks'] as $check) {
            $status = $check['status'] ?? null;
            if (isset($out['counts'][$status])) {
                $out['counts'][$status]++;
            }
        }

        if ($last->status === ProtectionCommand::STATUS_FAILED) {
            $out['state'] = 'failed';
            $out['error_code'] = $last->error_code;
            $out['message'] = 'The pre-flight check could not run on the PC'.($last->error_code ? ' ('.$last->error_code.')' : '').'. '.($summary['message'] ?? '');
            $out['message'] = trim($out['message']);

            return $out;
        }

        if ($out['checks'] === []) {
            // A "successful" job that carried no checks proves nothing.
            $out['state'] = 'failed';
            $out['message'] = 'The PC answered the pre-flight check without any results.';

            return $out;
        }

        $out['can_convert'] = ($native['can_convert'] ?? false) === true && $out['counts']['fail'] === 0;
        if (! $out['can_convert']) {
            $failed = array_values(array_filter($out['checks'], fn ($c) => ($c['status'] ?? null) === 'fail'));
            $out['state'] = 'failed';
            $out['message'] = $failed !== []
                ? 'This PC is not ready: '.implode(' ', array_map(fn ($c) => rtrim((string) ($c['detail'] ?? $c['id'] ?? ''), '.').'.', array_slice($failed, 0, 3)))
                : 'The PC reported that it cannot be converted.';

            return $out;
        }

        $finished = $last->finished_at;
        $out['state'] = $finished !== null && $finished->lt(now()->subHours(self::PREFLIGHT_MAX_AGE_HOURS)) ? 'stale' : 'passed';

        return $out;
    }

    /**
     * Everything the Device Detail section and the polling endpoint show.
     *
     * @return array<string,mixed>
     */
    public static function forDevice(Device $device, ?DeviceProtectionState $state = null): array
    {
        $state ??= DeviceProtectionState::query()->where('device_id', $device->id)->first();
        $layout = self::layoutPresent($state);
        $preflight = self::preflight($device->id);
        $install = self::latest($device->id, ProtectionActionCatalog::NATIVE_INSTALL);
        $block = $layout ? null : self::installBlock($device, $state);

        return [
            'layout_present' => $layout,
            'engine_installed' => $state?->engine_installed,
            // The adapter that carries the DMS traffic when it looks like a VPN: the PC stays offline after each protected restart until the VPN connects.
            'vpn' => $layout ? null : \App\Support\Protection\VpnAdapterDetector::detect(is_array($device->tags) ? $device->tags : null),
            'preflight' => $preflight,
            'install' => $install === null ? null : self::installView($install, $device->id),
            'uninstall' => ($c = self::latest($device->id, ProtectionActionCatalog::NATIVE_UNINSTALL)) ? self::commandView($c) : null,
            'boot_once' => ($c = self::latest($device->id, ProtectionActionCatalog::NATIVE_BOOT_ONCE)) ? self::commandView($c) : null,
            'can_install' => $block === null && ! $layout && $state?->engine_installed !== false,
            'install_block' => $block !== null ? ['code' => $block[0], 'message' => $block[1]] : null,
            'active' => ($install !== null && in_array($install->status, self::ACTIVE_INSTALL, true)),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private static function installView(ProtectionCommand $command, string $deviceId): array
    {
        $summary = is_array($command->result_summary) ? $command->result_summary : [];
        $native = is_array($summary['native'] ?? null) ? $summary['native'] : [];
        $progress = is_array($native['progress'] ?? null) ? $native['progress'] : null;

        $event = ProtectionEvent::query()
            ->where('device_id', $deviceId)
            ->where('type', self::PROGRESS_EVENT)
            ->where('occurred_at', '>=', $command->created_at)
            ->orderByDesc('occurred_at')
            ->orderByDesc('received_at')
            ->first();
        if ($event !== null) {
            $fromEvent = self::sanitizeProgress(is_array($event->details) ? $event->details : []);
            if ($fromEvent !== null) {
                $progress = $fromEvent + ['updated_at' => ProtectionTime::iso($event->occurred_at)];
            }
        }

        $state = match ($command->status) {
            ProtectionCommand::STATUS_PENDING_APPROVAL => 'awaiting_approval',
            ProtectionCommand::STATUS_QUEUED, ProtectionCommand::STATUS_SENT => 'queued',
            ProtectionCommand::STATUS_ACKED, ProtectionCommand::STATUS_RUNNING => 'running',
            default => $command->status,
        };
        $succeeded = $command->status === ProtectionCommand::STATUS_SUCCEEDED;

        // How long the PC has been at it, and whether it went quiet. Only while the install is really running on the PC.
        $now = ProtectionTime::now();
        $startedAt = $command->acked_at ?? $command->dispatched_at ?? $command->created_at;
        $running = $state === 'running';
        $lastSign = ProtectionTime::parse($progress['updated_at'] ?? null) ?? $startedAt;
        $silentMinutes = $running && $lastSign !== null ? max(0, intdiv($now->getTimestamp() - $lastSign->getTimestamp(), 60)) : null;

        return self::commandView($command) + [
            'state' => $state,
            'mode' => $command->params['mode'] ?? null,
            'phase' => $succeeded ? 'done' : ($progress['phase'] ?? null),
            'phase_label' => self::phaseLabel($succeeded ? 'done' : ($progress['phase'] ?? null)),
            'percent' => $succeeded ? 100 : ($progress['percent'] ?? null),
            'progress_message' => $progress['message'] ?? null,
            'progress_at' => $progress['updated_at'] ?? null,
            'started_at' => $running && $startedAt !== null ? ProtectionTime::iso($startedAt) : null,
            'running_for' => $running && $startedAt !== null ? self::duration($now->getTimestamp() - $startedAt->getTimestamp()) : null,
            'silent_minutes' => $silentMinutes,
            'progress_stale' => $silentMinutes !== null && $silentMinutes > self::PROGRESS_STALE_MINUTES,
            'restart_scheduled' => $native['restart_scheduled'] ?? null,
        ];
    }

    /** "1 h 30 min", "12 min", "2 h", "less than a minute": for how long the install has been running. */
    public static function duration(int $seconds): string
    {
        $minutes = intdiv(max(0, $seconds), 60);
        if ($minutes < 1) {
            return 'less than a minute';
        }
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return trim(($hours > 0 ? $hours.' h ' : '').($rest > 0 ? $rest.' min' : ''));
    }

    /**
     * @return array<string,mixed>
     */
    private static function commandView(ProtectionCommand $command): array
    {
        $summary = is_array($command->result_summary) ? $command->result_summary : [];

        return [
            'command_id' => $command->id,
            'batch_id' => $command->batch_id,
            'approval_id' => $command->approval_request_id,
            'status' => $command->status,
            'state' => match ($command->status) {
                ProtectionCommand::STATUS_PENDING_APPROVAL => 'awaiting_approval',
                ProtectionCommand::STATUS_QUEUED, ProtectionCommand::STATUS_SENT => 'queued',
                ProtectionCommand::STATUS_ACKED, ProtectionCommand::STATUS_RUNNING => 'running',
                default => $command->status,
            },
            'error_code' => $command->error_code,
            'message' => isset($summary['message']) && is_string($summary['message']) ? $summary['message'] : null,
            'created_at' => ProtectionTime::iso($command->created_at),
            'finished_at' => ProtectionTime::iso($command->finished_at),
        ];
    }

    private static function latest(string $deviceId, string $action): ?ProtectionCommand
    {
        return ProtectionCommand::query()->where('device_id', $deviceId)->where('action', $action)->orderByDesc('created_at')->first();
    }

    // ------------------------------------------------------------------------------------------------
    // Sanitising what the device sends (the summary stored on the command is bounded and typed)
    // ------------------------------------------------------------------------------------------------

    /**
     * @param  array<string,mixed>  $result  job result payload of `protection_native_preflight`
     * @return array<string,mixed>|null null when the result carries no checks
     */
    public static function sanitizePreflight(array $result): ?array
    {
        if (! isset($result['checks']) || ! is_array($result['checks']) || ! array_is_list($result['checks'])) {
            return null;
        }

        $checks = [];
        foreach (array_slice($result['checks'], 0, self::MAX_CHECKS) as $check) {
            if (! is_array($check)) {
                continue;
            }
            $status = is_string($check['status'] ?? null) ? strtolower($check['status']) : null;
            $id = is_string($check['id'] ?? null) ? $check['id'] : null;
            if ($id === null || $status === null || ! in_array($status, self::CHECK_STATUSES, true)) {
                continue;
            }
            $checks[] = [
                'id' => mb_substr($id, 0, 64),
                'status' => $status,
                'detail' => is_string($check['detail'] ?? null) ? mb_substr($check['detail'], 0, 400) : '',
            ];
        }
        if ($checks === []) {
            return null;
        }

        $estimate = null;
        if (is_array($result['estimate'] ?? null)) {
            $temp = $result['estimate']['temp_mb'] ?? null;
            $minutes = $result['estimate']['minutes'] ?? null;
            $estimate = array_filter([
                'temp_mb' => is_numeric($temp) && $temp >= 0 ? (int) $temp : null,
                'minutes' => is_numeric($minutes) && $minutes >= 0 ? (int) $minutes : null,
            ], fn ($v) => $v !== null) ?: null;
        }

        $hasFail = array_filter($checks, fn ($c) => $c['status'] === 'fail') !== [];

        return [
            'checks' => $checks,
            // A device that says "yes" next to a failed check is not believed.
            'can_convert' => ($result['can_convert'] ?? false) === true && ! $hasFail,
            'estimate' => $estimate,
        ];
    }

    /**
     * @param  array<string,mixed>  $source  an event's details or a running job result
     * @return array{phase:string,percent:?int,message:?string}|null
     */
    public static function sanitizeProgress(array $source): ?array
    {
        $phase = is_string($source['phase'] ?? null) ? strtolower(trim($source['phase'])) : null;
        if ($phase === null || preg_match('/^[a-z0-9_.\-]{1,48}$/', $phase) !== 1) {
            return null;
        }
        $percent = $source['percent'] ?? null;
        $percent = is_numeric($percent) ? max(0, min(100, (int) round((float) $percent))) : null;

        return [
            'phase' => $phase,
            'percent' => $percent,
            'message' => is_string($source['message'] ?? null) ? mb_substr($source['message'], 0, 200) : null,
        ];
    }

    /**
     * What is kept of an install job result.
     *
     * @param  array<string,mixed>  $result
     * @return array<string,mixed>|null
     */
    public static function sanitizeInstallResult(array $result): ?array
    {
        $out = [];
        if (is_bool($result['restart_scheduled'] ?? null)) {
            $out['restart_scheduled'] = $result['restart_scheduled'];
        }
        $progress = self::sanitizeProgress($result);
        if ($progress !== null) {
            $out['progress'] = $progress;
        }

        return $out === [] ? null : $out;
    }

    /**
     * Readable names of the install phases (`phase=<name>` of the engine console).
     */
    public static function phaseLabel(?string $phase): string
    {
        return [
            'preflight' => 'Checking the PC',
            'snapshot' => 'Taking a snapshot of Windows',
            'capture' => 'Copying Windows into an image',
            'create-vhdx' => 'Creating the protected disk',
            'create_vhdx' => 'Creating the protected disk',
            'apply' => 'Writing Windows into the protected disk',
            'bcd-ready' => 'Preparing the boot configuration',
            'bcd_ready' => 'Preparing the boot configuration',
            'provision' => 'Setting up DMS Native Protection',
            'service-os' => 'Setting up the recovery system',
            'service_os' => 'Setting up the recovery system',
            'cleanup' => 'Cleaning up temporary files',
            'done' => 'Finished, restart needed',
        ][(string) $phase] ?? ($phase !== null && $phase !== '' ? ucfirst(str_replace(['_', '-'], ' ', $phase)) : 'Waiting for the PC');
    }

    /**
     * @param  mixed  $value
     */
    private static function canonical(mixed $value): string
    {
        $sort = function (mixed $v) use (&$sort) {
            if (! is_array($v)) {
                return $v;
            }
            $list = array_is_list($v);
            $v = array_map($sort, $v);
            if (! $list) {
                ksort($v);
            }

            return $v;
        };

        return (string) json_encode($sort($value));
    }
}
