<?php

namespace App\Support\Protection;

use App\Exceptions\ProtectionException;
use App\Models\PolicyRule;
use App\Services\Protection\WorkstationProtectionRuleValidator;
use Illuminate\Validation\Rule;

/**
 * The operations offered by the Workstation Protection pages, how their form inputs are validated, and how the
 * validated inputs become the `params` of a ProtectionCommandService submission.
 *
 * The service validates again (strictly typed), so this class only has to produce correctly typed values and
 * friendly field errors. Modes and options the current engine build refuses (`thawed_locked`, `audit_only`,
 * `lock_users`) are listed as unsupported: they are shown disabled and are never submitted.
 */
final class UiOperations
{
    public const GROUPS = [
        'mode' => 'Protection mode',
        'uwf' => 'Microsoft UWF',
        'maintenance' => 'Maintenance',
        'status' => 'Status and diagnostics',
        'power' => 'Power and sessions',
        'message' => 'Messages and wake-up',
        'engine' => 'Engine',
        'console' => 'Console password',
        'native' => 'DMS Native Protection (experimental)',
    ];

    public const ENGINE_BUILD_NOTE = 'Not supported in this build of the engine: it refuses the request.';

    /** @var array<string,UiOperation>|null */
    private static ?array $definitions = null;

    /**
     * @return array<string,UiOperation> in picker order
     */
    public static function all(): array
    {
        if (self::$definitions !== null) {
            return self::$definitions;
        }

        $restartSoon = ['now', 'if_no_users'];
        $restartAny = ['none', 'now', 'if_no_users'];

        $operations = [
            new UiOperation('freeze_next', 'Freeze on next restart', 'set_mode', 'mode', false,
                'Requests frozen mode. Protection starts at the next restart; no restart is requested.'),
            new UiOperation('freeze_now', 'Freeze now (restart now)', 'set_mode', 'mode', true,
                'Requests frozen mode and restarts the device so the change takes effect immediately.',
                'The device restarts. Users lose unsaved work, and on a device that is already protected everything written to its protected volumes since the last restart is discarded.',
                'caution', null, null, $restartSoon),
            new UiOperation('thaw_next', 'Thaw on next restart', 'set_mode', 'mode', true,
                'Requests thawed mode. Protection is switched off from the next restart; no restart is requested.',
                'Thawed devices keep every change made to them, including unwanted ones, until they are frozen again.',
                'danger'),
            new UiOperation('thaw_now', 'Thaw now (restart now)', 'set_mode', 'mode', true,
                'Requests thawed mode and restarts the device so protection is off from the restart on.',
                'The device restarts and stays unprotected afterwards: every change made to it is permanent until it is frozen again. Users lose unsaved work.',
                'danger', null, null, $restartSoon),
            new UiOperation('thaw_restarts', 'Thaw for a number of restarts', 'set_mode', 'mode', true,
                'Thaws the device for the chosen number of restarts (1 to 50); it is frozen again automatically at the restart after the last one.',
                'Protection is off for the chosen number of restarts. Every change made meanwhile is permanent.',
                'danger', null, 'thaw-restarts', $restartAny),
            new UiOperation('thaw_locked', 'Thaw with restricted use', 'set_mode', 'mode', true,
                'Thawed mode with ordinary interactive use restricted.', null, 'neutral', self::ENGINE_BUILD_NOTE),
            new UiOperation('audit_only', 'Audit only (record changes)', 'set_mode', 'mode', true,
                'No write redirection; protection-relevant changes are recorded as events.', null, 'neutral', self::ENGINE_BUILD_NOTE),

            // Microsoft UWF (Enterprise, Education and IoT editions). PCs that UWF cannot serve are skipped, with the reason, before anything is sent.
            new UiOperation('uwf_setup', 'UWF: set up and freeze C:', 'configure', 'uwf', true,
                'Sets up Microsoft UWF on C: with the same settings as the policy "Microsoft UWF: Freeze C:" (disk overlay, the DMS agent folders kept, fast startup off). A PC that was never frozen is frozen from the next restart. If the UWF feature is not turned on yet, the PC turns it on first and reports that a restart is needed: restart it, then run this again.',
                'Only for Enterprise, Education and IoT Enterprise editions; other PCs are skipped, and so are PCs that DMS Native Protection protects. It does not change the freeze state of a PC that already has one: a PC that was unfrozen stays unfrozen until you freeze it.',
                'caution', null, null, ['now', 'if_no_users', 'none'], ProtectionProviders::UWF),
            new UiOperation('uwf_freeze_now', 'UWF: freeze now (restart now)', 'set_mode', 'uwf', true,
                'Freezes the PCs that Microsoft UWF protects and restarts them so C: is restored at every restart from then on.',
                'The PCs restart. Users lose unsaved work. PCs without UWF set up are skipped.',
                'caution', null, null, $restartSoon, ProtectionProviders::UWF),
            new UiOperation('uwf_freeze_next', 'UWF: freeze on next restart', 'set_mode', 'uwf', false,
                'Freezes the PCs that Microsoft UWF protects from their next restart; no restart is requested. PCs without UWF set up are skipped.',
                null, 'neutral', null, null, [], ProtectionProviders::UWF),
            new UiOperation('uwf_thaw_now', 'UWF: unfreeze now (restart now)', 'set_mode', 'uwf', true,
                'Turns Microsoft UWF protection off and restarts the PCs, so changes are kept from the restart on.',
                'The PCs restart and stay unprotected afterwards: every change made to them is permanent until they are frozen again. Users lose unsaved work.',
                'danger', null, null, $restartSoon, ProtectionProviders::UWF),
            new UiOperation('uwf_thaw_next', 'UWF: unfreeze on next restart', 'set_mode', 'uwf', true,
                'Turns Microsoft UWF protection off from the next restart; no restart is requested. PCs without UWF set up are skipped.',
                'Unfrozen PCs keep every change made to them, including unwanted ones, until they are frozen again.',
                'danger', null, null, [], ProtectionProviders::UWF),

            new UiOperation('maintenance_now', 'Start maintenance now', 'maintenance', 'maintenance', true,
                'Thaws the device, runs the chosen tasks, and freezes it again when they finish or the window ends.',
                'Each device restarts to enter and to leave the maintenance session. Users lose unsaved work.',
                'caution', null, 'maintenance'),
            new UiOperation('maintenance_cancel', 'Cancel running maintenance', 'maintenance_cancel', 'maintenance', true,
                'Ends the maintenance session the device reports and re-requests its previous mode.',
                'Devices that report no running maintenance are skipped.', 'caution'),

            new UiOperation('discard_maintenance', 'Discard maintenance changes', 'discard_maintenance', 'maintenance', true,
                'Throws away everything changed on the device while it was thawed or in maintenance and goes back to its protected state. Needs your password and a reason.',
                'Every change made since the device was thawed is lost for good: installed software, updates and settings. The device needs a restart to be protected again. Only devices protected by DMS Native Protection (reboot to restore) can do this.',
                'danger', null, null, ['now', 'if_no_users', 'none']),

            new UiOperation('status', 'Refresh status', 'status', 'status', false,
                'Asks the device for a fresh protection report.'),
            new UiOperation('diagnostics', 'Collect diagnostics', 'diagnostics', 'status', false,
                'Runs the pre-flight checks and returns recent events and the engine log tail.'),

            new UiOperation('restart', 'Restart', 'power', 'power', true,
                'Restarts the device.',
                'Users lose unsaved work. On a protected device a restart discards everything written to its protected volumes.',
                'danger', null, 'power'),
            new UiOperation('shutdown', 'Shut down', 'power', 'power', true,
                'Shuts the device down.',
                'The device stays off until someone starts it (or Wake-on-LAN reaches it). Users lose unsaved work.',
                'danger', null, 'power'),
            new UiOperation('logoff', 'Log off users', 'power', 'power', true,
                'Signs out every interactive user.',
                'Users lose unsaved work.', 'danger', null, 'power'),
            new UiOperation('lock', 'Lock workstation', 'power', 'power', false,
                'Locks the interactive session.'),
            new UiOperation('wake_on_lan', 'Wake-on-LAN', 'wake_on_lan', 'power', false,
                'Wakes offline devices through an online device on the same network. Online devices are skipped.'),

            new UiOperation('notify', 'Notify users', 'notify', 'message', true,
                'Shows a message to the people signed in on the device.', null, 'neutral', null, 'notify'),

            new UiOperation('engine_install', 'Deploy engine', 'engine_install', 'engine', true,
                'Installs or updates the protection engine from a registered release.',
                'The engine cannot be installed or upgraded while the current session is protected: the device answers state_conflict. Thaw it first.',
                'caution', null, 'engine-install'),
            new UiOperation('engine_uninstall', 'Uninstall engine', 'engine_uninstall', 'engine', true,
                'Removes the protection engine. Needs your password and a reason.',
                'Removes protection from the devices. The device refuses while a volume is protected in the current or next session.',
                'danger'),

            new UiOperation('set_local_password', 'Push console password', 'set_local_password', 'console', true,
                'Sends the stored local console password hash (never the password) to the devices.', null, 'caution'),

            new UiOperation('native_preflight', 'Check PC for DMS Native Protection', 'native_preflight', 'native', false,
                'Read-only check on the PC: Windows edition, UEFI and Secure Boot, BitLocker, free disk space, disk health and more. It changes nothing.'),
            new UiOperation('native_install', 'Install DMS Native Protection', 'native_install', 'native', true,
                'Experimental. Moves Windows into a protected virtual disk (convert this PC, or build it from a Windows image). The original Windows stays on the PC as the recovery system.',
                'The PC restarts and then boots from the protected disk. Experimental: test on a spare lab PC with a full disk backup first. BitLocker must be off. Needs your password.',
                'danger', null, 'native-install', ['if_no_users', 'now', 'none']),
            new UiOperation('native_uninstall', 'Uninstall DMS Native Protection', 'native_uninstall', 'native', true,
                'Removes DMS Native Protection and returns the PC to its original Windows. The PC restarts into the recovery system to do it.',
                'Everything stored only inside the protected disk since the last baseline is lost. Needs your password and a reason.',
                'danger'),
            new UiOperation('native_boot_once', 'Recovery boot (once)', 'native_boot_once', 'native', true,
                'Starts the original Windows (recovery system) on the next boot only. The following restart returns to the protected disk.',
                'The PC is not protected while it runs the recovery system, and DMS cannot reach it there: the DMS agent runs only in the protected Windows. Someone has to restart the PC locally (at the PC or through Remote Desktop) to return to the protected disk.',
                'caution', null, null, ['now', 'if_no_users', 'none']),

            // Launched from their own pages (policies, volumes, persistent storage); not part of the generic picker.
            new UiOperation('configure_policy', 'Push policy configuration', 'configure', null, true,
                'Sends the configuration of a protection policy version to the devices.',
                'Configuration only: it never changes the current freeze or thaw mode of a device.',
                'caution', null, 'configure-policy', $restartAny),
            new UiOperation('configure_volume', 'Change volume protection', 'configure', null, true,
                'Turns restore-on-restart on or off for a volume, and optionally changes the overlay.',
                'Configuration only. A device refuses an overlay change while its filter is active in the current session.',
                'caution', null, 'configure-volume', $restartAny),
            new UiOperation('configure_persistent', 'Configure persistent spaces', 'configure', null, true,
                'Asks the devices to create persistent spaces, or removes all of them.',
                'Native driver: needs the host volume thawed (a frozen device refuses with persistent_space_requires_thawed). UWF refuses non-empty lists (provider_unavailable). The server accepts the request; the device decides.',
                'caution', null, 'configure-persistent', $restartAny),
        ];

        $map = [];
        foreach ($operations as $operation) {
            $map[$operation->key] = $operation;
        }

        return self::$definitions = $map;
    }

    public static function find(mixed $key): ?UiOperation
    {
        return is_string($key) ? (self::all()[$key] ?? null) : null;
    }

    /**
     * Picker groups limited to what the user may do (an operation the user lacks the permission for is hidden).
     *
     * @return array<string,array{label:string,ops:list<UiOperation>}>
     */
    public static function picker(ProtectionAccess $access): array
    {
        $groups = [];
        foreach (self::all() as $operation) {
            if ($operation->group === null || ! $access->canAction($operation->action)) {
                continue;
            }
            $groups[$operation->group]['label'] = self::GROUPS[$operation->group];
            $groups[$operation->group]['ops'][] = $operation;
        }

        return $groups;
    }

    /**
     * Initial values of the review form.
     *
     * @return array<string,mixed>
     */
    public static function defaults(UiOperation $op): array
    {
        $power = [
            'restart' => 'This computer will restart shortly.',
            'shutdown' => 'This computer will shut down shortly.',
            'logoff' => 'You will be signed out shortly.',
        ];

        return [
            'restart_when' => $op->restartChoices[0] ?? 'none',
            'restart_delay' => 60,
            'restart_message' => 'This computer will restart to change its protection settings.',
            'restarts' => 1,
            'power_delay' => 60,
            'power_message' => $power[$op->key] ?? '',
            'only_if_no_users' => false,
            'force' => false,
            'allow_downgrade' => false,
            'notify_title' => '',
            'notify_message' => '',
            'notify_timeout' => 0,
            'duration_minutes' => 120,
            'require_no_users' => false,
            'restart_delay_seconds' => 120,
            'maintenance_notify_title' => '',
            'maintenance_notify_message' => '',
            'task_packages' => [],
            'task_script' => '',
            'task_script_run_as' => 'system',
            'task_script_timeout' => 300,
            'task_inventory' => false,
            'task_continue_on_error' => false,
            'mode' => 'convert',
            'image_url' => '',
            'image_sha256' => '',
            'image_index' => 1,
            'fixed_vhdx' => false,
            'ack_backup' => false,
            'ack_bitlocker' => false,
            'ack_experimental' => false,
            'wave_size' => '',
            'wave_gap_minutes' => '',
            'provider' => 'auto',
            'protect' => '1',
            'ps_mode' => 'set',
            'ps_hidden' => false,
            'reason' => '',
            'expires_in_minutes' => '',
            'stagger_seconds' => '',
            'public_base_url' => '',
        ];
    }

    /**
     * Laravel validation rules of the review form of an operation.
     *
     * @return array<string,mixed>
     */
    public static function rules(UiOperation $op): array
    {
        $rules = [
            'reason' => $op->reasonRequired() ? ['required', 'string', 'min:3', 'max:500'] : ['nullable', 'string', 'max:500'],
            'expires_in_minutes' => ['nullable', 'integer', 'min:1', 'max:10080'],
            'stagger_seconds' => ['nullable', 'integer', 'min:0', 'max:3600'],
        ];

        if ($op->canRestart()) {
            $rules['restart_when'] = ['required', Rule::in($op->restartChoices)];
            $rules['restart_delay'] = ['nullable', 'integer', 'min:0', 'max:3600'];
            $rules['restart_message'] = ['nullable', 'string', 'max:500'];
        }

        switch ($op->key) {
            case 'thaw_restarts':
                $rules['restarts'] = ['required', 'integer', 'min:1', 'max:50'];
                break;

            case 'restart':
            case 'shutdown':
            case 'logoff':
                $rules['power_delay'] = ['nullable', 'integer', 'min:0', 'max:3600'];
                $rules['power_message'] = ['nullable', 'string', 'max:500'];
                $rules['only_if_no_users'] = ['nullable', 'boolean'];
                $rules['force'] = ['nullable', 'boolean'];
                break;

            case 'notify':
                $rules['notify_title'] = ['required', 'string', 'max:120'];
                $rules['notify_message'] = ['required', 'string', 'max:1000'];
                $rules['notify_timeout'] = ['nullable', 'integer', 'min:0', 'max:3600'];
                break;

            case 'engine_install':
                $rules['release_id'] = ['required', 'uuid'];
                $rules['force'] = ['nullable', 'boolean'];
                $rules['allow_downgrade'] = ['nullable', 'boolean'];
                $rules['public_base_url'] = ['nullable', 'url', 'max:255'];
                break;

            case 'native_install':
                $rules['mode'] = ['required', Rule::in(['convert', 'image'])];
                $rules['image_url'] = ['nullable', 'required_if:mode,image', 'url', 'max:1000'];
                $rules['image_sha256'] = ['nullable', 'required_if:mode,image', 'regex:/^[A-Fa-f0-9]{64}$/'];
                $rules['image_index'] = ['nullable', 'integer', 'min:1', 'max:99'];
                $rules['fixed_vhdx'] = ['nullable', 'boolean'];
                // Written confirmations: the operator states the preconditions the engine cannot check for them.
                $rules['ack_backup'] = ['accepted'];
                $rules['ack_bitlocker'] = ['accepted'];
                $rules['ack_experimental'] = ['accepted'];
                $rules['wave_size'] = ['nullable', 'integer', 'min:1', 'max:500', 'required_with:wave_gap_minutes'];
                $rules['wave_gap_minutes'] = ['nullable', 'integer', 'min:1', 'max:1440', 'required_with:wave_size'];
                break;

            case 'maintenance_now':
                $rules['duration_minutes'] = ['required', 'integer', 'min:15', 'max:1440'];
                $rules['require_no_users'] = ['nullable', 'boolean'];
                $rules['restart_delay_seconds'] = ['nullable', 'integer', 'min:0', 'max:3600'];
                $rules['maintenance_notify_title'] = ['nullable', 'string', 'max:120'];
                $rules['maintenance_notify_message'] = ['nullable', 'string', 'max:500'];
                $rules['task_packages'] = ['nullable', 'array', 'max:50'];
                $rules['task_packages.*'] = ['uuid'];
                $rules['task_script'] = ['nullable', 'string', 'max:20000'];
                $rules['task_script_run_as'] = ['nullable', Rule::in(['default', 'elevated', 'system'])];
                $rules['task_script_timeout'] = ['nullable', 'integer', 'min:30', 'max:3600'];
                $rules['task_inventory'] = ['nullable', 'boolean'];
                $rules['task_continue_on_error'] = ['nullable', 'boolean'];
                $rules['public_base_url'] = ['nullable', 'url', 'max:255'];
                break;

            case 'configure_policy':
                $rules['policy_version_id'] = ['required', 'uuid'];
                break;

            case 'configure_volume':
                $rules['volume'] = ['required', 'regex:/^[A-Za-z]:$/'];
                $rules['provider'] = ['nullable', Rule::in(ProtectionProviders::ruleIds())];
                $rules['protect'] = ['required', Rule::in(['0', '1'])];
                $rules['overlay_type'] = ['nullable', Rule::in(['ram', 'disk'])];
                $rules['overlay_max_mb'] = ['nullable', 'integer', 'min:128', 'max:1048576'];
                $rules['overlay_warning_mb'] = ['nullable', 'integer', 'min:64', 'max:1048576'];
                $rules['overlay_critical_mb'] = ['nullable', 'integer', 'min:64', 'max:1048576'];
                break;

            case 'configure_persistent':
                $rules['ps_mode'] = ['required', Rule::in(['set', 'clear'])];
                $rules['ps_label'] = ['nullable', 'required_if:ps_mode,set', 'string', 'max:64'];
                $rules['ps_drive_letter'] = ['nullable', 'regex:/^[A-Za-z]:$/'];
                $rules['ps_size_mb'] = ['nullable', 'integer', 'min:1', 'max:10485760'];
                $rules['ps_hidden'] = ['nullable', 'boolean'];
                break;
        }

        return $rules;
    }

    /**
     * The input names the review form of an operation uses (so a page can hand initial values to the review step).
     *
     * @return list<string>
     */
    public static function inputKeys(UiOperation $op): array
    {
        $keys = [];
        foreach (array_keys(self::rules($op)) as $key) {
            $keys[] = str_ends_with($key, '.*') ? substr($key, 0, -2) : $key;
        }

        return array_values(array_unique($keys));
    }

    /**
     * Service params for an operation. $input is validated form input (or empty for operations without a review step,
     * which then run with their defaults).
     *
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public static function params(UiOperation $op, array $input): array
    {
        $input = $input + self::defaults($op);

        return match ($op->key) {
            'freeze_next' => ['mode' => 'frozen', 'restart' => self::noRestart()],
            'thaw_next' => ['mode' => 'thawed', 'restart' => self::noRestart()],
            'freeze_now' => ['mode' => 'frozen', 'restart' => self::restart($op, $input)],
            'thaw_now' => ['mode' => 'thawed', 'restart' => self::restart($op, $input)],
            'thaw_restarts' => ['mode' => 'thawed_restarts', 'restarts' => (int) $input['restarts'], 'restart' => self::restart($op, $input)],
            'thaw_locked' => ['mode' => 'thawed_locked', 'restart' => self::noRestart()],
            'audit_only' => ['mode' => 'audit_only', 'restart' => self::noRestart()],

            'uwf_setup' => UwfBaseline::CONFIG + ['restart' => self::restart($op, $input)],
            'uwf_freeze_now' => ['mode' => 'frozen', 'restart' => self::restart($op, $input)],
            'uwf_freeze_next' => ['mode' => 'frozen', 'restart' => self::noRestart()],
            'uwf_thaw_now' => ['mode' => 'thawed', 'restart' => self::restart($op, $input)],
            'uwf_thaw_next' => ['mode' => 'thawed', 'restart' => self::noRestart()],

            'maintenance_now' => self::maintenance($input),
            'discard_maintenance' => ['restart' => self::restart($op, $input)],
            'maintenance_cancel', 'status', 'engine_uninstall', 'set_local_password' => [],
            'native_preflight', 'native_uninstall' => [],
            'native_boot_once' => ['target' => 'service-os', 'restart' => self::restart($op, $input)],
            'native_install' => self::nativeInstall($op, $input),
            'diagnostics' => ['include_events' => true, 'max_events' => 200],

            'restart', 'shutdown', 'logoff' => [
                'action' => $op->key,
                'delay_seconds' => self::int($input['power_delay'], 60),
                'message' => trim((string) $input['power_message']),
                'only_if_no_users' => self::bool($input['only_if_no_users']),
                'force' => self::bool($input['force']),
            ],
            'lock' => ['action' => 'lock', 'delay_seconds' => 0, 'message' => '', 'only_if_no_users' => false, 'force' => false],
            'wake_on_lan' => ['port' => 9, 'broadcast' => null],

            'notify' => [
                'title' => trim((string) $input['notify_title']),
                'message' => trim((string) $input['notify_message']),
                'timeout_seconds' => self::int($input['notify_timeout'], 0),
            ],

            'engine_install' => [
                'release_id' => strtolower(trim((string) ($input['release_id'] ?? ''))),
                'force' => self::bool($input['force']),
                'allow_downgrade' => self::bool($input['allow_downgrade']),
            ],

            'configure_policy' => self::configurePolicy($op, $input),
            'configure_volume' => self::configureVolume($op, $input),
            'configure_persistent' => self::configurePersistent($op, $input),

            default => throw new \InvalidArgumentException('Unknown operation '.$op->key),
        };
    }

    // ------------------------------------------------------------------------------------------------

    /**
     * @return array{when:string,delay_seconds:int,message:string}
     */
    private static function noRestart(): array
    {
        return ['when' => 'none', 'delay_seconds' => 0, 'message' => ''];
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array{when:string,delay_seconds:int,message:string}
     */
    private static function restart(UiOperation $op, array $input): array
    {
        $when = (string) ($input['restart_when'] ?? '');
        if (! in_array($when, $op->restartChoices, true)) {
            $when = $op->restartChoices[0] ?? 'none';
        }
        if ($when === 'none') {
            return self::noRestart();
        }

        return [
            'when' => $when,
            'delay_seconds' => self::int($input['restart_delay'], 60),
            'message' => trim((string) $input['restart_message']),
        ];
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    private static function maintenance(array $input): array
    {
        $params = [
            'duration_minutes' => self::int($input['duration_minutes'], 120),
            // The engine refuses lock_users in this build, so it is never requested.
            'lock_users' => false,
            'require_no_users' => self::bool($input['require_no_users']),
            'restart_delay_seconds' => self::int($input['restart_delay_seconds'], 120),
            'on_failure' => 'refreeze',
            'tasks' => MaintenanceInput::tasks($input),
        ];

        $notify = MaintenanceInput::notify($input, 'maintenance_notify_title', 'maintenance_notify_message');
        if ($notify !== null) {
            $params['notify'] = $notify;
        }

        return $params;
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    private static function nativeInstall(UiOperation $op, array $input): array
    {
        $mode = ($input['mode'] ?? 'convert') === 'image' ? 'image' : 'convert';
        $params = ['mode' => $mode, 'fixed_vhdx' => self::bool($input['fixed_vhdx']), 'restart' => self::restart($op, $input)];
        if ($mode === 'image') {
            $params['image'] = [
                'url' => trim((string) ($input['image_url'] ?? '')),
                'sha256' => strtolower(trim((string) ($input['image_sha256'] ?? ''))),
                'index' => self::int($input['image_index'] ?? 1, 1),
            ];
        }

        return $params;
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    private static function configurePolicy(UiOperation $op, array $input): array
    {
        $versionId = strtolower(trim((string) ($input['policy_version_id'] ?? '')));
        $rule = $versionId === '' ? null : PolicyRule::query()
            ->where('policy_version_id', $versionId)
            ->where('rule_type', WorkstationProtectionRuleValidator::RULE_TYPE)
            ->first();

        if ($rule === null || ! is_array($rule->rule_config)) {
            throw ProtectionException::validation(['policy_version_id' => ['This policy version has no workstation_protection rule.']]);
        }

        return $rule->rule_config + ['restart' => self::restart($op, $input)];
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    private static function configureVolume(UiOperation $op, array $input): array
    {
        $config = ['volumes' => [['volume' => strtoupper(trim((string) ($input['volume'] ?? ''))), 'protect' => (string) ($input['protect'] ?? '1') === '1']]];
        if (in_array($input['provider'] ?? null, ProtectionProviders::ruleIds(), true) && $input['provider'] !== 'auto') {
            $config = ['provider' => (string) $input['provider']] + $config;
        }

        $overlay = [];
        if (! empty($input['overlay_type'])) {
            $overlay['type'] = (string) $input['overlay_type'];
        }
        foreach (['overlay_max_mb' => 'max_size_mb', 'overlay_warning_mb' => 'warning_threshold_mb', 'overlay_critical_mb' => 'critical_threshold_mb'] as $field => $key) {
            if (isset($input[$field]) && $input[$field] !== '' && is_numeric($input[$field])) {
                $overlay[$key] = (int) $input[$field];
            }
        }
        if ($overlay !== []) {
            $config['overlay'] = $overlay;
        }

        return $config + ['restart' => self::restart($op, $input)];
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    private static function configurePersistent(UiOperation $op, array $input): array
    {
        if (($input['ps_mode'] ?? 'set') === 'clear') {
            return ['persistent_spaces' => [], 'restart' => self::restart($op, $input)];
        }

        $space = ['label' => trim((string) ($input['ps_label'] ?? ''))];
        if (! empty($input['ps_drive_letter'])) {
            $space['drive_letter'] = strtoupper(trim((string) $input['ps_drive_letter']));
        }
        if (isset($input['ps_size_mb']) && $input['ps_size_mb'] !== '' && is_numeric($input['ps_size_mb'])) {
            $space['size_mb'] = (int) $input['ps_size_mb'];
        }
        $space['hidden'] = self::bool($input['ps_hidden'] ?? false);

        return ['persistent_spaces' => [$space], 'restart' => self::restart($op, $input)];
    }

    private static function int(mixed $value, int $default): int
    {
        return is_numeric($value) ? (int) $value : $default;
    }

    private static function bool(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
