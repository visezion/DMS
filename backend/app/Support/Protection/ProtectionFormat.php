<?php

namespace App\Support\Protection;

use App\Services\Protection\ProtectionStatus;
use App\Services\Protection\ProtectionTime;
use App\Support\Admin\UiText;

/**
 * Display helpers shared by the Workstation Protection pages. Pure formatting: nothing here decides a protection
 * status (the only status vocabulary is ProtectionStatus::DISPLAY_STATUSES / DISPLAY_LABELS), and nothing
 * returns CSS classes (Tailwind only sees class names written in Blade files).
 */
final class ProtectionFormat
{
    public const EMPTY = "\u{2014}";

    /**
     * Date and time in the application timezone, e.g. "2026-11-27 10:00 EET". Accepts the UTC ISO strings the
     * presenter produces, Carbon instances and DateTime objects.
     */
    public static function dateTime(mixed $value, bool $withZone = true): string
    {
        $time = ProtectionTime::parse($value);

        return $time === null ? self::EMPTY : $time->format($withZone ? 'Y-m-d H:i T' : 'Y-m-d H:i');
    }

    public static function ago(mixed $value): ?string
    {
        return ProtectionTime::parse($value)?->diffForHumans();
    }

    /**
     * The label of a display status. Anything that is not a known display status is "Unknown", never "Protected".
     */
    public static function statusLabel(?string $status): string
    {
        return ProtectionStatus::DISPLAY_LABELS[(string) $status] ?? ProtectionStatus::DISPLAY_LABELS['unknown'];
    }

    public static function bytes(int|float|null $bytes): string
    {
        if ($bytes === null) {
            return self::EMPTY;
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $value = (float) $bytes;
        $unit = 0;
        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return ($unit === 0 ? (string) (int) $value : number_format($value, 1)).' '.$units[$unit];
    }

    public static function megabytes(int|float|null $mb): string
    {
        if ($mb === null) {
            return self::EMPTY;
        }

        return $mb >= 1024 ? number_format($mb / 1024, 1).' GB' : rtrim(rtrim(number_format((float) $mb, 1), '0'), '.').' MB';
    }

    public static function percent(int|float|null $percent): string
    {
        return $percent === null ? self::EMPTY : rtrim(rtrim(number_format((float) $percent, 1), '0'), '.').'%';
    }

    public static function minutes(?int $minutes): string
    {
        if ($minutes === null) {
            return self::EMPTY;
        }
        if ($minutes < 60) {
            return $minutes.' min';
        }

        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return $rest === 0 ? $hours.' h' : $hours.' h '.$rest.' min';
    }

    /**
     * "pending_restart" => "Pending restart".
     */
    public static function humanize(?string $code): string
    {
        if ($code === null || $code === '') {
            return self::EMPTY;
        }

        return ucfirst(str_replace(['_', '-'], ' ', $code));
    }

    public static function shortHash(?string $hash, int $length = 12): string
    {
        return $hash === null || $hash === '' ? self::EMPTY : substr($hash, 0, $length);
    }

    /**
     * Requested mode (what the operator asked for). It is never a statement about current protection.
     */
    public static function modeLabel(?string $mode, ?int $restartsRemaining = null): string
    {
        $label = match ($mode) {
            'frozen' => 'Frozen',
            'thawed' => 'Thawed',
            'thawed_locked' => 'Thawed (locked)',
            'thawed_restarts' => 'Thawed for restarts',
            'maintenance' => 'Maintenance',
            'audit_only' => 'Audit only',
            'emergency_recovery' => 'Emergency recovery',
            null, '' => 'Not reported',
            default => self::humanize($mode),
        };

        if ($mode === 'thawed_restarts' && $restartsRemaining !== null) {
            $label .= ' ('.$restartsRemaining.' left)';
        }

        return $label;
    }

    /** A readable name of an event type (the stored key is kept for filters); unknown types read as words. */
    public static function eventTypeLabel(?string $type): string
    {
        return [
            'first_report' => 'First report received',
            'protection_report_invalid' => 'Invalid protection report',
            'effective_state_changed' => 'Protection state changed',
            'display_status_changed' => 'Status changed',
            'restart_required_changed' => 'Restart requirement changed',
            'overlay_status_changed' => 'Overlay status changed',
            'driver_volume_failed' => 'Driver could not protect a volume',
            'maintenance_phase_changed' => 'Maintenance phase changed',
            'engine_installed' => 'Engine installed',
            'engine_removed' => 'Engine removed',
            'engine_version_changed' => 'Engine version changed',
            'recovery_key_received' => 'Recovery key received',
            'recovery_key_rotated' => 'Recovery key rotated',
            'recovery_key_refused' => 'Recovery key refused',
            'recovery_key_forgotten' => 'Recovery key forgotten',
            'command_finished' => 'Command finished',
            'maintenance_window_missed' => 'Maintenance window missed',
            'maintenance_blocked' => 'Maintenance blocked',
            'maintenance_skipped' => 'Maintenance skipped',
            'maintenance_dispatched' => 'Maintenance started',
            'maintenance_finished' => 'Maintenance finished',
            'protection_notice' => 'Protection notice',
            'job_state_conflict' => 'Job state conflict',
            'late_result_ignored' => 'Late result ignored',
        ][(string) $type] ?? self::humanize($type);
    }

    public static function actionLabel(?string $action): string
    {
        return [
            'set_mode' => 'Protection mode',
            'configure' => 'Configuration',
            'status' => 'Status refresh',
            'diagnostics' => 'Diagnostics',
            'maintenance' => 'Maintenance',
            'maintenance_cancel' => 'Cancel maintenance',
            'discard_maintenance' => 'Discard maintenance changes',
            'engine_install' => 'Engine install',
            'engine_uninstall' => 'Engine uninstall',
            'set_local_password' => 'Console password',
            'power' => 'Power action',
            'notify' => 'Notification',
            'wake_on_lan' => 'Wake-on-LAN',
            'native_preflight' => 'Native Protection check',
            'native_install' => 'Native Protection install',
            'native_uninstall' => 'Native Protection uninstall',
            'native_boot_once' => 'Recovery boot (once)',
        ][(string) $action] ?? self::humanize($action);
    }

    public static function commandStatusLabel(?string $status): string
    {
        return [
            'pending_approval' => 'Waiting for approval',
            'queued' => 'Queued',
            'sent' => 'Sent to device',
            'acked' => 'Acknowledged',
            'running' => 'Running',
            'succeeded' => 'Succeeded',
            'failed' => 'Failed',
            'expired' => 'Expired',
            'cancelled' => 'Canceled',
            'rejected' => 'Rejected',
        ][(string) $status] ?? self::humanize($status);
    }

    /**
     * Badge tone (see components/protection/badge) of a command status.
     */
    public static function commandTone(?string $status): string
    {
        return match ($status) {
            'succeeded' => 'emerald',
            'failed', 'rejected' => 'rose',
            'pending_approval', 'expired' => 'amber',
            'queued', 'sent', 'acked', 'running' => 'sky',
            default => 'slate',
        };
    }

    /**
     * Badge tone of a maintenance execution status.
     */
    public static function executionTone(?string $status): string
    {
        return match ($status) {
            'completed' => 'emerald',
            'failed', 'timed_out' => 'rose',
            'running', 'dispatched' => 'sky',
            'scheduled' => 'indigo',
            'skipped' => 'amber',
            default => 'slate',
        };
    }

    /**
     * Short statement for command-history rows.
     *
     * @param  array<string,mixed>|null  $params
     */
    public static function paramSummary(string $action, ?array $params): string
    {
        $params = $params ?? [];
        $restart = is_array($params['restart'] ?? null) ? $params['restart'] : [];
        $restartText = ($restart['when'] ?? 'none') === 'none' ? 'no restart' : 'restart '.str_replace('_', ' ', (string) $restart['when']).(($restart['delay_seconds'] ?? 0) > 0 ? ' in '.(int) $restart['delay_seconds'].'s' : '');

        return match ($action) {
            'set_mode' => trim(self::modeLabel($params['mode'] ?? null).(isset($params['restarts']) ? ' x'.(int) $params['restarts'] : '').', '.$restartText),
            'configure' => 'Configuration push'.(isset($params['volumes']) ? ', '.count((array) $params['volumes']).' volume setting(s)' : '').(isset($params['restart']) ? ', '.$restartText : ''),
            'maintenance' => self::minutes((int) ($params['duration_minutes'] ?? 0)).' window, '.count((array) ($params['tasks'] ?? [])).' task(s)',
            'maintenance_cancel' => 'Cancel the running maintenance',
            'discard_maintenance' => 'Discard the changes made in maintenance, '.$restartText,
            'power' => ucfirst((string) ($params['action'] ?? 'power')).((int) ($params['delay_seconds'] ?? 0) > 0 ? ' in '.(int) $params['delay_seconds'].'s' : ''),
            'notify' => (string) ($params['title'] ?? 'Message'),
            'engine_install' => 'Release '.self::shortHash((string) ($params['release_id'] ?? ''), 8).(($params['force'] ?? false) ? ' (forced)' : '').(($params['allow_downgrade'] ?? false) ? ' (rollback allowed)' : ''),
            'diagnostics' => 'Diagnostics'.(($params['include_events'] ?? true) ? ' with events' : ''),
            'wake_on_lan' => 'Wake-on-LAN, port '.(int) ($params['port'] ?? 9),
            'native_preflight' => 'Check whether this PC can be converted',
            'native_install' => (($params['mode'] ?? 'convert') === 'image' ? 'Install from image' : 'Convert this PC').(($params['fixed_vhdx'] ?? false) ? ', fixed-size disk' : '').', '.$restartText,
            'native_uninstall' => 'Remove DMS Native Protection',
            'native_boot_once' => 'Boot the original Windows once',
            default => '',
        };
    }

    /**
     * The readable name of a form field for an error list: the validation attribute name of the language, else the field key with
     * spaces, with the first letter in capitals the way the language writes them (Turkish i becomes a dotted capital).
     */
    public static function fieldLabel(string $field): string
    {
        $bare = (string) preg_replace('/^(params|config|payload)\./', '', $field);
        $key = 'validation.attributes.'.$bare;
        $named = trans($key);
        $label = $named !== $key ? (string) $named : str_replace(['.', '_'], ' ', $bare);

        $first = mb_substr($label, 0, 1);
        $upper = (str_starts_with((string) app()->getLocale(), 'tr') && $first === 'i') ? 'İ' : mb_strtoupper($first);

        return $upper.mb_substr($label, 1);
    }

    /**
     * Plain-language hint for an error code (contract section 6 plus the codes the server itself produces).
     */
    public static function errorHint(?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        return [
            'restart_pending' => 'The PC must restart to finish a protection change. Restart it when nobody is working on it.',
            'engine_unavailable' => 'The engine service did not answer on the device.',
            'engine_service_start' => 'The agent found the protection engine service stopped and tried to start it. The message says whether that worked.',
            'engine_not_ready_at_agent_start' => 'At start-up the agent waited for the protection engine, but it did not report ready within 2 minutes. The agent went on without it.',
            'unsupported_api_version' => 'The engine speaks a different API version than the agent.',
            'provider_unavailable' => 'No usable protection provider, or the provider does not support what was asked (for example persistent spaces, or commit/servicing with the native driver).',
            'edition_unsupported' => 'This Windows edition cannot be protected by the available provider.',
            'not_elevated' => 'The agent is not running with the rights this operation needs.',
            'invalid_request' => 'The engine refused the request (for example a mode, a volume or an overlay type that this provider does not support).',
            'exclusion_denied' => 'An exclusion is on the engine deny-list.',
            'state_conflict' => 'The device state does not allow this operation right now (for example a volume is protected in the current session).',
            'maintenance_active' => 'A maintenance session is already running on the device.',
            'maintenance_not_found' => 'The device has no maintenance session with that id.',
            'restart_required' => 'Windows needs a restart before this can complete.',
            'overlay_critical' => 'The overlay is nearly full.',
            'overlay_exhausted' => 'The overlay is full.',
            'verification_failed' => 'The engine could not read back the configuration, so it claims nothing.',
            'timeout' => 'The operation timed out.',
            'delivery_unacked' => 'The device kept checking in but never acknowledged the command, so the server stopped sending it. Check the agent on that PC.',
            'unauthorized' => 'The engine refused the caller.',
            'recovery_code_invalid' => 'The recovery code was wrong, used or expired.',
            'recovery_locked_out' => 'Too many wrong recovery codes; the device is locked out for 15 minutes.',
            'artifact_hash_mismatch' => 'The downloaded file does not match the registered SHA-256.',
            'download_failed' => 'The device could not download the file.',
            'install_failed' => 'The installation failed on the device.',
            'internal_error' => 'The engine reported an unexpected failure.',
            'recovery_key_withheld' => 'Not a failure: the agent kept the recovery key on the PC because the DMS address is not https, so offline recovery codes cannot be made for this PC yet. Move DMS to https; the agent sends the key at the next report.',
            'layout_moved' => 'The pass-through layout of a volume no longer matches the disk (the volume was defragmented, resized or moved while the driver was not watching). The driver protects nothing on it until the layout is rebuilt in a thawed session.',
            'state_space_unavailable' => 'The state space (a small virtual disk holding the engine and agent state on a frozen system volume) did not attach. State writes fail closed; restart the PC thawed and check the engine log.',
            'host_volume_low_space' => 'The disk that holds the protected Windows image is running low on free space. Restarting no longer has room to start from a clean copy, so protection can stop working. Free space on C: (move or delete user data that is not in a persistent folder) or enlarge the disk.',
            'boot_configuration_tampered' => 'The boot configuration was changed outside DMS Native Protection (the boot entries are not what the engine set). The next restart may not start from the protected copy. Collect diagnostics; do not restart the PC until the boot entries are checked.',
            'baseline_integrity_failed' => 'The protected baseline image no longer matches what DMS recorded when it was frozen. Treat the baseline as untrusted: collect diagnostics and plan to rebuild it in a thawed maintenance session.',
            'child_rotation_failed' => 'The engine could not prepare a clean disposable disk for the next restart, so the next boot would not start from a clean state. Collect diagnostics before the PC restarts.',
            'preflight_missing' => 'Run "Check this PC" first. An install is only created after a finished pre-flight check.',
            'preflight_failed' => 'The last pre-flight check did not pass. Fix what it names (for example turn BitLocker off) and check the PC again.',
            'preflight_stale' => 'The last pre-flight check is too old (the disk, BitLocker or pending updates may have changed). Check the PC again.',
            'native_layout_present' => 'This PC already reports a DMS Native Protection layout.',
            'native_layout_missing' => 'This PC does not report a DMS Native Protection layout, so there is nothing to uninstall or to boot into.',
            'native_install_in_progress' => 'An install is already waiting for approval or running on this PC.',
            'native_boot_not_active' => 'DMS Native Protection is configured but Windows is not running from the DMS virtual disk, so nothing is being protected in this session. The device may have been started from another boot entry.',
            'cancelled' => 'Canceled by an operator.',
            'superseded' => 'Replaced by a newer mode or configuration command for the same device.',
            'expired' => 'The device did not pick the command up in time.',
            'approval_rejected' => 'The approval was rejected.',
            'approval_expired' => 'Nobody decided the approval within 24 hours.',
            'job_removed' => 'The underlying job was removed.',
            'device_missing' => 'The device no longer exists.',
            'target_mac_unknown' => 'No MAC address is known for the device.',
            'target_network_unknown' => 'No IPv4 network is known for the device.',
            'no_relay_available' => 'No online device on the same network could send the wake-up packet.',
            'public_base_url_unreachable' => 'The download link would point at localhost; set the artifact base URL in Protection Settings.',
            'local_password_not_configured' => 'No console password is stored on the server yet.',
        ][$code] ?? null;
    }

    /**
     * Plain-language reasons the engine gives for not scheduling a restart it was asked for (result.restart.deferred_reason).
     * The command itself still succeeded: the change is only waiting for the next restart, so the PC is NOT in its new state yet.
     *
     * @var array<string,array{title:string,text:string}>
     */
    private const RESTART_DEFERRALS = [
        'restart_loop_guard' => [
            'title' => 'Waiting for restart',
            'text' => 'The PC did not restart because it already restarted several times in the last hour (restart loop guard).',
        ],
        'users_signed_in' => [
            'title' => 'Waiting until nobody is signed in',
            'text' => 'The restart was held back because someone is signed in on the PC.',
        ],
        'executor_unavailable' => [
            'title' => 'Waiting for restart',
            'text' => 'The PC could not start the restart itself (its restart helper was not available).',
        ],
    ];

    /**
     * The restart a command asked for but the engine did not schedule (result.restart.scheduled === false), or null.
     *
     * @param  array<string,mixed>|null  $summary  a command's result_summary
     * @return array{reason:string,title:string,text:string}|null
     */
    public static function restartDeferral(?array $summary): ?array
    {
        $restart = $summary['restart'] ?? null;
        if (! is_array($restart) || ($restart['scheduled'] ?? null) !== false || ($restart['requested'] ?? 'none') === 'none') {
            return null;
        }
        return self::restartDeferralFor((string) ($restart['deferred_reason'] ?? ''));
    }

    /**
     * Title and plain text for one reason (restart_loop_guard, users_signed_in, executor_unavailable, or anything else the engine sends).
     *
     * @return array{reason:string,title:string,text:string}
     */
    public static function restartDeferralFor(string $reason): array
    {
        $known = self::RESTART_DEFERRALS[$reason] ?? [
            'title' => 'Waiting for restart',
            'text' => $reason !== '' ? 'The PC did not restart ('.str_replace('_', ' ', $reason).').' : 'The PC did not restart.',
        ];

        return ['reason' => $reason] + $known;
    }

    /**
     * Operator-facing notice when the engine did not schedule a requested restart, or null.
     *
     * @param  array<string,mixed>|null  $summary  a command's result_summary
     */
    public static function restartNotice(?array $summary): ?string
    {
        $deferral = self::restartDeferral($summary);

        return $deferral === null ? null : $deferral['title'].': '.$deferral['text'].' The change applies at the next restart.';
    }

    /**
     * Plain-language text for the `details.reason` an engine attaches to an invalid_request / provider_unavailable refusal.
     */
    public static function reasonHint(?string $reason): ?string
    {
        return [
            'system_volume_not_supported' => 'This driver build protects secondary volumes only, never the system volume (C:). Update the driver, or use the UWF provider for C:.',
            'system_volume_not_ready' => 'The system volume is not ready to be frozen in this session: paging file, hibernation, Fast Startup, System Restore, a dedicated dump file or scheduled defragmentation is still in effect. Restart the PC thawed so the engine can apply its changes, then freeze again.',
            'layout_moved' => 'The pass-through layout of the volume no longer matches the disk. Thaw the volume and let the engine rebuild the layout before freezing again.',
            'bitlocker_present' => 'DMS Native Protection cannot be used while BitLocker protects the system disk (Microsoft does not support BitLocker on a disk that Windows boots from as a VHDX). Use another provider, or decrypt the disk through an approved maintenance procedure.',
            'native_boot_not_active' => 'Windows is not running from the DMS virtual disk. The device must be converted and restarted into the protected boot entry first.',
            'persistent_space_requires_thawed' => 'Creating or deleting a persistent space changes the volume layout, so it needs the host volume thawed. Thaw the device, change the spaces, then freeze again.',
            'driver_lacks_capability' => 'The installed driver does not have a capability this configuration needs (system volume or disk overlay). Update the driver or choose a different setup.',
            'paging_or_dump_on_volume' => 'The volume holds the paging file or a crash dump file, so the driver refuses to protect it. Move them to an unprotected volume.',
            'overlay_type_not_supported' => 'This driver build supports a RAM overlay only (older protocol); update the driver to use a disk overlay.',
        ][(string) $reason] ?? null;
    }

    /**
     * Why a maintenance window did not run, or ended the way it did (API section 8.3).
     */
    public static function maintenanceOutcome(?string $outcome): ?string
    {
        if ($outcome === null || $outcome === '') {
            return null;
        }

        return [
            'no_protection_report' => 'The device never sent a protection report.',
            'engine_not_installed' => 'The protection engine is not installed on the device.',
            'no_provider_ready' => 'Protection is not set up on the device yet (no protection method is ready).',
            'unsupported' => 'The device cannot be protected, so there is nothing to maintain.',
            'blackout' => 'Blocked by a blackout period.',
            'window_missed' => 'The window had already ended when the scheduler opened it (the scheduler was not running).',
            'window_too_short' => 'Less than 15 minutes were left in the window when the device could start.',
            'window_ended' => 'The device did not start before the window ended.',
            'device_missing' => 'The device no longer exists.',
            'schedule_deleted' => 'The schedule was deleted before the window started.',
            'expired' => 'The command was not delivered in time.',
            'dispatch_rejected' => 'The server could not create the maintenance command.',
            'dispatch_failed' => 'The server could not dispatch the maintenance command.',
            'no_result' => 'The device never reported a result.',
        ][$outcome] ?? null;
    }

    /**
     * @param  list<int>|null  $isoDays  1 = Monday ... 7 = Sunday
     */
    public static function weekdays(?array $isoDays): string
    {
        $names = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

        return collect($isoDays ?? [])->map(fn ($day) => $names[(int) $day] ?? null)->filter()->implode(', ');
    }

    /**
     * Sentence for a presented schedule (ProtectionPresenter::schedule()).
     *
     * @param  array<string,mixed>  $schedule
     */
    public static function recurrence(array $schedule): string
    {
        $rule = (array) ($schedule['recurrence'] ?? []);
        $interval = max(1, (int) ($rule['interval'] ?? 1));
        $time = (string) ($schedule['local_start_time'] ?? '');
        $zone = (string) ($schedule['timezone'] ?? '');

        // Whole-sentence templates, translated as one phrase (the page translator cannot reorder words around the day names and
        // the time zone), then filled in. Day names are translated one by one.
        $type = $rule['type'] ?? null;
        $template = match ($type) {
            'once' => 'Once on :date at :time (:zone)',
            'daily' => $interval === 1 ? 'Every day at :time (:zone), :range' : 'Every :n days at :time (:zone), :range',
            'weekly' => $interval === 1 ? 'Every week on :days at :time (:zone), :range' : 'Every :n weeks on :days at :time (:zone), :range',
            'monthly' => $interval === 1 ? 'Every month on day :day at :time (:zone), :range' : 'Every :n months on day :day at :time (:zone), :range',
            default => 'Unknown recurrence at :time (:zone), :range',
        };
        $range = empty($rule['end_date']) ? UiText::t('from :start') : UiText::t('from :start until :end');
        $days = collect(explode(', ', self::weekdays($rule['weekdays'] ?? [])))->filter()->map(fn (string $d) => UiText::t($d))->implode(', ');

        return strtr(UiText::t($template), [
            ':range' => strtr($range, [':start' => (string) ($rule['start_date'] ?? '?'), ':end' => (string) ($rule['end_date'] ?? '')]),
            ':date' => (string) ($rule['start_date'] ?? '?'),
            ':days' => $days,
            ':day' => (string) ($rule['day_of_month'] ?? '?'),
            ':n' => (string) $interval,
            ':time' => $time,
            ':zone' => $zone,
        ]);
    }

    /**
     * Pretty JSON for detail blocks; never throws.
     */
    public static function json(mixed $value): string
    {
        $encoded = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $encoded === false ? '' : $encoded;
    }

    /**
     * @param  array<string,mixed>  $filters
     */
    public static function filterSummary(array $filters, ?string $groupName = null): string
    {
        $parts = [];
        foreach ($filters as $key => $value) {
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            $text = is_array($value) ? implode(', ', $value) : (string) $value;
            if ($key === 'group_id') {
                $text = $groupName ?? $text;
                $key = 'group';
            }
            if ($key === 'status') {
                $text = collect(explode(',', $text))->map(fn ($s) => self::statusLabel(trim($s)))->implode(', ');
            }
            $parts[] = str_replace('_', ' ', (string) $key).': '.$text;
        }

        return implode('; ', $parts);
    }
}
