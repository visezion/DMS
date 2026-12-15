<?php

namespace App\Services\Protection;

use App\Exceptions\ProtectionException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Validates and normalises the `params` of an admin command per action, with the limits of
 * contract section 4 (restart counts 1-50, delays 0-3600, ...). The returned array is what is
 * stored on `protection_commands.params`; the job payload is derived from it by the command service.
 */
class ProtectionCommandValidator
{
    public const SET_MODE_MODES = ['frozen', 'thawed', 'thawed_locked', 'thawed_restarts', 'audit_only'];
    public const RESTART_WHEN = ['none', 'now', 'if_no_users'];
    public const NATIVE_INSTALL_MODES = ['convert', 'image'];
    public const POWER_ACTIONS = ['restart', 'shutdown', 'logoff', 'lock'];

    public function __construct(
        private readonly WorkstationProtectionRuleValidator $ruleValidator,
        private readonly MaintenanceTaskBuilder $tasks,
    ) {
    }

    /**
     * @param  array<string,mixed>  $params
     * @return array<string,mixed>
     */
    public function normalize(string $action, array $params): array
    {
        return match ($action) {
            ProtectionActionCatalog::SET_MODE => $this->setMode($params),
            ProtectionActionCatalog::CONFIGURE => $this->configure($params),
            ProtectionActionCatalog::STATUS => $this->empty($params),
            ProtectionActionCatalog::DIAGNOSTICS => $this->diagnostics($params),
            ProtectionActionCatalog::MAINTENANCE => $this->maintenance($params),
            ProtectionActionCatalog::MAINTENANCE_CANCEL => $this->maintenanceCancel($params),
            ProtectionActionCatalog::DISCARD_MAINTENANCE => $this->discardMaintenance($params),
            ProtectionActionCatalog::ENGINE_INSTALL => $this->engineInstall($params),
            ProtectionActionCatalog::ENGINE_UNINSTALL => $this->empty($params),
            ProtectionActionCatalog::NATIVE_PREFLIGHT, ProtectionActionCatalog::NATIVE_UNINSTALL => $this->empty($params),
            ProtectionActionCatalog::NATIVE_INSTALL => $this->nativeInstall($params),
            ProtectionActionCatalog::NATIVE_BOOT_ONCE => $this->nativeBootOnce($params),
            ProtectionActionCatalog::SET_LOCAL_PASSWORD => $this->empty($params),
            ProtectionActionCatalog::POWER => $this->power($params),
            ProtectionActionCatalog::NOTIFY => $this->notify($params),
            ProtectionActionCatalog::WAKE_ON_LAN => $this->wakeOnLan($params),
            default => throw ProtectionException::validation(['action' => ['Unknown protection action.']]),
        };
    }

    /**
     * @param  array<string,mixed>  $params
     * @return array<string,mixed>
     */
    private function setMode(array $params): array
    {
        $validator = Validator::make($params, [
            'mode' => ['required', 'string', 'in:'.implode(',', self::SET_MODE_MODES)],
            'restarts' => ['nullable', 'integer', 'min:1', 'max:50'],
            'restart' => ['nullable', 'array'],
        ]);
        $this->failIfInvalid($validator);

        $mode = (string) $params['mode'];
        $errors = [];
        if ($mode === 'thawed_restarts' && ! isset($params['restarts'])) {
            $errors['params.restarts'][] = 'restarts (1-50) is required when mode is thawed_restarts.';
        }
        if ($mode !== 'thawed_restarts' && isset($params['restarts'])) {
            $errors['params.restarts'][] = 'restarts is only allowed when mode is thawed_restarts.';
        }
        $restart = $this->restart($params['restart'] ?? null, $errors);
        if ($errors !== []) {
            throw ProtectionException::validation($errors);
        }

        $normalized = ['mode' => $mode, 'restart' => $restart];
        if ($mode === 'thawed_restarts') {
            $normalized['restarts'] = (int) $params['restarts'];
        }

        return $normalized;
    }

    /**
     * @param  array<string,mixed>  $params
     * @return array<string,mixed>
     */
    private function configure(array $params): array
    {
        $config = $params;
        $restartInput = $config['restart'] ?? null;
        unset($config['restart']);

        $result = $this->ruleValidator->validate($config);
        $errors = [];
        foreach ($result['errors'] as $error) {
            $errors['params.'.$error['path']][] = $error['message'];
        }
        $restart = $restartInput === null ? null : $this->restart($restartInput, $errors);
        if ($errors !== []) {
            throw ProtectionException::validation($errors);
        }

        $normalized = $result['config'];
        if ($restart !== null) {
            $normalized['restart'] = $restart;
        }

        return $normalized;
    }

    /**
     * @param  array<string,mixed>  $params
     * @return array<string,mixed>
     */
    private function diagnostics(array $params): array
    {
        $validator = Validator::make($params, [
            'include_events' => ['nullable', 'boolean'],
            'max_events' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);
        $this->failIfInvalid($validator);

        return [
            'include_events' => (bool) ($params['include_events'] ?? true),
            'max_events' => (int) ($params['max_events'] ?? 200),
        ];
    }

    /**
     * Ad-hoc maintenance (the same shape a schedule produces). Stored as intent; the job payload is built at dispatch.
     *
     * @param  array<string,mixed>  $params
     * @return array<string,mixed>
     */
    private function maintenance(array $params): array
    {
        $validator = Validator::make($params, [
            'duration_minutes' => ['required', 'integer', 'min:15', 'max:1440'],
            'lock_users' => ['nullable', 'boolean'],
            'require_no_users' => ['nullable', 'boolean'],
            'restart_delay_seconds' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'on_failure' => ['nullable', 'string', 'in:refreeze'],
            'notify' => ['nullable', 'array'],
            'notify.title' => ['nullable', 'string', 'max:120'],
            'notify.message' => ['nullable', 'string', 'max:500'],
            'tasks' => ['required', 'array'],
        ]);
        $this->failIfInvalid($validator);

        $normalized = [
            'duration_minutes' => (int) $params['duration_minutes'],
            // Off unless asked for: the current engine build refuses lock_users, so a default of true would fail every window.
            'lock_users' => (bool) ($params['lock_users'] ?? false),
            'require_no_users' => (bool) ($params['require_no_users'] ?? false),
            'restart_delay_seconds' => (int) ($params['restart_delay_seconds'] ?? 120),
            'on_failure' => (string) ($params['on_failure'] ?? 'refreeze'),
            'tasks' => $this->tasks->normalize($params['tasks'], 'params.tasks'),
        ];
        if (isset($params['notify']) && is_array($params['notify'])) {
            $normalized['notify'] = [
                'title' => (string) ($params['notify']['title'] ?? 'Scheduled maintenance'),
                'message' => (string) ($params['notify']['message'] ?? 'This computer will restart for maintenance.'),
            ];
        }

        return $normalized;
    }

    /**
     * @param  array<string,mixed>  $params
     * @return array<string,mixed>
     */
    private function maintenanceCancel(array $params): array
    {
        $validator = Validator::make($params, ['maintenance_id' => ['required', 'string']]);
        $this->failIfInvalid($validator);

        if (! Str::isUuid((string) $params['maintenance_id'])) {
            throw ProtectionException::validation(['params.maintenance_id' => ['maintenance_id must be a UUID.']]);
        }

        return ['maintenance_id' => strtolower((string) $params['maintenance_id'])];
    }

    /**
     * Throws away the changes of the maintenance (thawed) session. maintenance_id is optional: without it the device discards
     * whatever thawed session it is in. The restart object is the usual one (a restart is needed to be protected again).
     *
     * @param  array<string,mixed>  $params
     * @return array<string,mixed>
     */
    private function discardMaintenance(array $params): array
    {
        $validator = Validator::make($params, ['maintenance_id' => ['nullable', 'string'], 'restart' => ['nullable', 'array']]);
        $this->failIfInvalid($validator);

        $errors = [];
        $normalized = [];
        if (isset($params['maintenance_id']) && $params['maintenance_id'] !== '') {
            if (! Str::isUuid((string) $params['maintenance_id'])) {
                $errors['params.maintenance_id'][] = 'maintenance_id must be a UUID.';
            } else {
                $normalized['maintenance_id'] = strtolower((string) $params['maintenance_id']);
            }
        }
        $normalized['restart'] = $this->restart($params['restart'] ?? null, $errors);
        if ($errors !== []) {
            throw ProtectionException::validation($errors);
        }

        return $normalized;
    }

    /**
     * @param  array<string,mixed>  $params
     * @return array<string,mixed>
     */
    private function engineInstall(array $params): array
    {
        $validator = Validator::make($params, [
            'release_id' => ['required', 'uuid'],
            'force' => ['nullable', 'boolean'],
            'allow_downgrade' => ['nullable', 'boolean'],
        ]);
        $this->failIfInvalid($validator);

        return [
            'release_id' => strtolower((string) $params['release_id']),
            'force' => (bool) ($params['force'] ?? false),
            // The agent refuses a release older than the installed engine unless the job says so (contract 4).
            'allow_downgrade' => (bool) ($params['allow_downgrade'] ?? false),
        ];
    }

    /**
     * `native_install` (DMS Native Protection, experimental): mode convert|image, image {url, sha256, index} for mode image,
     * fixed_vhdx, restart. The image reference is checked here (https/http URL a client PC can reach, 64-hex SHA-256).
     *
     * @param  array<string,mixed>  $params
     * @return array<string,mixed>
     */
    private function nativeInstall(array $params): array
    {
        $errors = [];
        $mode = $params['mode'] ?? null;
        if (! is_string($mode) || ! in_array($mode, self::NATIVE_INSTALL_MODES, true)) {
            $errors['params.mode'][] = 'mode must be one of: '.implode(', ', self::NATIVE_INSTALL_MODES).'.';
        }

        $fixed = $params['fixed_vhdx'] ?? false;
        if (! is_bool($fixed)) {
            $errors['params.fixed_vhdx'][] = 'fixed_vhdx must be true or false.';
        }

        $image = null;
        if ($mode === 'image') {
            $raw = $params['image'] ?? null;
            if (! is_array($raw) || ($raw !== [] && array_is_list($raw))) {
                $errors['params.image'][] = 'image {url, sha256, index} is required when mode is image.';
            } else {
                $url = $raw['url'] ?? null;
                $sha = $raw['sha256'] ?? null;
                $index = $raw['index'] ?? 1;
                if (! is_string($url) || strlen($url) > 1000 || filter_var($url, FILTER_VALIDATE_URL) === false || ! in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                    $errors['params.image.url'][] = 'image.url must be an http(s) link to a WIM image (max 1000 characters).';
                } elseif (\App\Services\Packages\PackagePayloadBuilder::isLocalOnlyHost($url)) {
                    $errors['params.image.url'][] = 'image.url cannot point to localhost: use a LAN IP or DNS name the client PC can reach.';
                }
                if (! is_string($sha) || preg_match('/^[A-Fa-f0-9]{64}$/', $sha) !== 1) {
                    $errors['params.image.sha256'][] = 'image.sha256 must be the 64-character SHA-256 of the image.';
                }
                if (! is_int($index) || $index < 1 || $index > 99) {
                    $errors['params.image.index'][] = 'image.index must be an integer between 1 and 99.';
                }
                if ($errors === []) {
                    $image = ['url' => $url, 'sha256' => strtolower($sha), 'index' => $index];
                }
            }
        } elseif ($mode === 'convert' && isset($params['image'])) {
            $errors['params.image'][] = 'image is only allowed when mode is image.';
        }

        $restart = $this->restart($params['restart'] ?? null, $errors);
        if ($errors !== []) {
            throw ProtectionException::validation($errors);
        }

        $normalized = ['mode' => $mode, 'fixed_vhdx' => $fixed, 'restart' => $restart];
        if ($image !== null) {
            $normalized['image'] = $image;
        }

        return $normalized;
    }

    /**
     * `native_boot_once`: one recovery boot into the original Windows (service OS). An optional restart is additive.
     *
     * @param  array<string,mixed>  $params
     * @return array<string,mixed>
     */
    private function nativeBootOnce(array $params): array
    {
        $errors = [];
        $target = $params['target'] ?? null;
        if ($target !== 'service-os') {
            $errors['params.target'][] = 'target must be service-os.';
        }
        $restart = $this->restart($params['restart'] ?? null, $errors);
        if ($errors !== []) {
            throw ProtectionException::validation($errors);
        }

        return ['target' => 'service-os', 'restart' => $restart];
    }

    /**
     * @param  array<string,mixed>  $params
     * @return array<string,mixed>
     */
    private function power(array $params): array
    {
        $validator = Validator::make($params, [
            'action' => ['required', 'string', 'in:'.implode(',', self::POWER_ACTIONS)],
            'delay_seconds' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'message' => ['nullable', 'string', 'max:500'],
            'only_if_no_users' => ['nullable', 'boolean'],
            'force' => ['nullable', 'boolean'],
            // logoff of one person only (account lifecycle); agents before AdAccountLifecycleService::USER_LOGOFF_MIN_AGENT ignore it.
            'user' => ['nullable', 'string', 'max:104', 'regex:/^[^\x00-\x1f"\/\[\]:;|=,+*?<>@]+$/'],
        ]);
        $this->failIfInvalid($validator);
        if (isset($params['user']) && $params['user'] !== '' && $params['action'] !== 'logoff') {
            throw ProtectionException::validation(['params.user' => ['user is only allowed with the logoff action.']]);
        }

        return [
            'action' => (string) $params['action'],
            'delay_seconds' => (int) ($params['delay_seconds'] ?? 0),
            'message' => (string) ($params['message'] ?? ''),
            'only_if_no_users' => (bool) ($params['only_if_no_users'] ?? false),
            'force' => (bool) ($params['force'] ?? false),
        ] + (isset($params['user']) && $params['user'] !== '' ? ['user' => (string) $params['user']] : []);
    }

    /**
     * @param  array<string,mixed>  $params
     * @return array<string,mixed>
     */
    private function notify(array $params): array
    {
        $validator = Validator::make($params, [
            'title' => ['required', 'string', 'max:120'],
            'message' => ['required', 'string', 'max:1000'],
            'timeout_seconds' => ['nullable', 'integer', 'min:0', 'max:3600'],
        ]);
        $this->failIfInvalid($validator);

        return [
            'title' => trim((string) $params['title']),
            'message' => trim((string) $params['message']),
            'timeout_seconds' => (int) ($params['timeout_seconds'] ?? 0),
        ];
    }

    /**
     * @param  array<string,mixed>  $params
     * @return array<string,mixed>
     */
    private function wakeOnLan(array $params): array
    {
        $validator = Validator::make($params, [
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'broadcast' => ['nullable', 'ipv4'],
            'known_off' => ['nullable', 'boolean'],
        ]);
        $this->failIfInvalid($validator);

        return [
            'port' => (int) ($params['port'] ?? 9),
            'broadcast' => isset($params['broadcast']) ? (string) $params['broadcast'] : null,
        ] + (! empty($params['known_off']) ? ['known_off' => true] : []);
    }

    /**
     * @param  array<string,mixed>  $params
     * @return array<string,mixed>
     */
    private function empty(array $params): array
    {
        return [];
    }

    /**
     * @param  array<string,mixed>  $errors
     * @return array{when:string,delay_seconds:int,message:string}
     */
    private function restart(mixed $restart, array &$errors): array
    {
        $normalized = ['when' => 'none', 'delay_seconds' => 0, 'message' => ''];
        if ($restart === null) {
            return $normalized;
        }
        if (! is_array($restart) || ($restart !== [] && array_is_list($restart))) {
            $errors['params.restart'][] = 'restart must be an object.';

            return $normalized;
        }

        $when = $restart['when'] ?? 'none';
        if (! is_string($when) || ! in_array($when, self::RESTART_WHEN, true)) {
            $errors['params.restart.when'][] = 'restart.when must be one of: '.implode(', ', self::RESTART_WHEN).'.';
        } else {
            $normalized['when'] = $when;
        }

        $delay = $restart['delay_seconds'] ?? 0;
        if (! is_int($delay) || $delay < 0 || $delay > 3600) {
            $errors['params.restart.delay_seconds'][] = 'restart.delay_seconds must be an integer between 0 and 3600.';
        } else {
            $normalized['delay_seconds'] = $delay;
        }

        $message = $restart['message'] ?? '';
        if (! is_string($message) || strlen($message) > 500) {
            $errors['params.restart.message'][] = 'restart.message must be text of at most 500 characters.';
        } else {
            $normalized['message'] = $message;
        }

        return $normalized;
    }

    private function failIfInvalid(\Illuminate\Validation\Validator $validator): void
    {
        if ($validator->fails()) {
            $errors = [];
            foreach ($validator->errors()->toArray() as $field => $messages) {
                $errors['params.'.$field] = $messages;
            }

            throw ProtectionException::validation($errors);
        }
    }
}
