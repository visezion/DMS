<?php

namespace App\Services\Protection;

use App\Exceptions\ProtectionException;
use App\Models\ControlPlaneSetting;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Services\Packages\PackagePayloadBuilder;
use App\Services\Packages\PackagePayloadException;
use Illuminate\Support\Str;

/**
 * Maintenance tasks, in two forms:
 *
 *  - intent (stored on schedules / commands): references to package versions and approved scripts,
 *      {type: package,   package_version_id, action: install, continue_on_error}
 *      {type: script,    script, run_as, timeout_seconds, continue_on_error}
 *      {type: inventory, continue_on_error}                      (software inventory reconcile)
 *  - payload (inside the protection_maintenance job, contract 4.1):
 *      {job_type, payload, continue_on_error}  built with the existing package payload builder.
 *
 * Package artifacts get fresh signed download links every time a payload is built, so schedules
 * never store expiring URLs.
 */
class MaintenanceTaskBuilder
{
    public const MAX_TASKS = 50;
    public const RUN_AS = ['default', 'elevated', 'system'];

    public function __construct(private readonly PackagePayloadBuilder $packages)
    {
    }

    /**
     * Validates task intents and returns them normalised. Package versions must exist (in the caller's
     * tenant) and scripts must be approved (hash on the allow-list, or auto-allow enabled).
     *
     * @return list<array<string,mixed>>
     */
    public function normalize(mixed $tasks, string $field = 'tasks'): array
    {
        if (! is_array($tasks) || ! array_is_list($tasks) || $tasks === []) {
            throw ProtectionException::validation([$field => ['At least one maintenance task is required.']]);
        }
        if (count($tasks) > self::MAX_TASKS) {
            throw ProtectionException::validation([$field => [sprintf('At most %d tasks are allowed.', self::MAX_TASKS)]]);
        }

        $errors = [];
        $normalized = [];
        foreach ($tasks as $index => $task) {
            $path = "$field.$index";
            if (! is_array($task)) {
                $errors[$path][] = 'Each task must be an object.';
                continue;
            }

            $continue = $task['continue_on_error'] ?? false;
            if (! is_bool($continue)) {
                $errors["$path.continue_on_error"][] = 'continue_on_error must be true or false.';
                continue;
            }

            $type = $task['type'] ?? null;
            if ($type === 'package') {
                $versionId = $task['package_version_id'] ?? null;
                $action = $task['action'] ?? 'install';
                if (! is_string($versionId) || ! Str::isUuid($versionId)) {
                    $errors["$path.package_version_id"][] = 'package_version_id must be a UUID.';
                    continue;
                }
                if ($action !== 'install') {
                    $errors["$path.action"][] = 'Only install tasks are supported in maintenance windows; use an approved script task for removals.';
                    continue;
                }
                $version = PackageVersion::query()->find($versionId);
                $package = $version ? PackageModel::query()->find($version->package_id) : null;
                if (! $version || ! $package) {
                    $errors["$path.package_version_id"][] = 'Package version not found.';
                    continue;
                }
                $normalized[] = ['type' => 'package', 'package_version_id' => $versionId, 'action' => 'install', 'continue_on_error' => $continue];
            } elseif ($type === 'script') {
                $script = $task['script'] ?? null;
                if (! is_string($script) || trim($script) === '' || strlen($script) > 20000) {
                    $errors["$path.script"][] = 'script is required (max 20000 characters).';
                    continue;
                }
                $runAs = $task['run_as'] ?? 'system';
                if (! is_string($runAs) || ! in_array($runAs, self::RUN_AS, true)) {
                    $errors["$path.run_as"][] = 'run_as must be one of: '.implode(', ', self::RUN_AS).'.';
                    continue;
                }
                $timeout = $task['timeout_seconds'] ?? 300;
                if (! is_int($timeout) || $timeout < 30 || $timeout > 3600) {
                    $errors["$path.timeout_seconds"][] = 'timeout_seconds must be an integer between 30 and 3600.';
                    continue;
                }
                $hash = strtolower(hash('sha256', $script));
                if (! $this->isScriptApproved($hash)) {
                    $errors["$path.script"][] = 'This script is not approved. Add its SHA-256 ('.$hash.') to the approved script list first.';
                    continue;
                }
                $normalized[] = ['type' => 'script', 'script' => $script, 'run_as' => $runAs, 'timeout_seconds' => $timeout, 'continue_on_error' => $continue];
            } elseif ($type === 'inventory') {
                $normalized[] = ['type' => 'inventory', 'continue_on_error' => $continue];
            } else {
                $errors["$path.type"][] = 'type must be one of: package, script, inventory.';
            }
        }

        if ($errors !== []) {
            throw ProtectionException::validation($errors);
        }

        return $normalized;
    }

    /**
     * @param  list<array<string,mixed>>  $intents  output of normalize()
     * @return list<array{job_type:string,payload:array<string,mixed>,continue_on_error:bool}>
     */
    public function build(array $intents, string $publicBaseUrl, int $artifactTtlHours = 24): array
    {
        $tasks = [];
        foreach ($intents as $index => $intent) {
            $continue = (bool) ($intent['continue_on_error'] ?? false);
            switch ($intent['type'] ?? null) {
                case 'package':
                    $version = PackageVersion::query()->find((string) $intent['package_version_id']);
                    if (! $version) {
                        throw ProtectionException::rule('task_package_missing', sprintf('Task %d: package version no longer exists.', $index + 1));
                    }
                    try {
                        $built = $this->packages->buildInstall($version, $publicBaseUrl, $artifactTtlHours);
                    } catch (PackagePayloadException $e) {
                        throw ProtectionException::rule('task_payload_failed', sprintf('Task %d: %s', $index + 1, $e->getMessage()));
                    }
                    $tasks[] = ['job_type' => $built['job_type'], 'payload' => $built['payload'], 'continue_on_error' => $continue];
                    break;

                case 'script':
                    $script = (string) $intent['script'];
                    $tasks[] = [
                        'job_type' => 'run_command',
                        'payload' => [
                            'script' => $script,
                            'script_sha256' => strtolower(hash('sha256', $script)),
                            'run_as' => (string) $intent['run_as'],
                            'timeout_seconds' => (int) $intent['timeout_seconds'],
                        ],
                        'continue_on_error' => $continue,
                    ];
                    break;

                case 'inventory':
                    // Never an empty payload: it is stored and re-sent as JSON, where an empty PHP array becomes `[]`,
                    // and the agent reads every payload as an object. The existing remediation planner uses the same
                    // {"reason": ...} shape for this job type, and the handler ignores the content.
                    $tasks[] = ['job_type' => 'reconcile_software_inventory', 'payload' => ['reason' => 'protection_maintenance'], 'continue_on_error' => $continue];
                    break;

                default:
                    throw ProtectionException::rule('task_invalid', sprintf('Task %d has an unknown type.', $index + 1));
            }
        }

        return $tasks;
    }

    /**
     * Base URL used for artifact links when no request context exists (scheduler): the explicit
     * protection setting, else APP_URL.
     */
    public function artifactBaseUrl(?string $override = null): string
    {
        if (is_string($override) && trim($override) !== '') {
            return rtrim(trim($override), '/');
        }

        $setting = ControlPlaneSetting::query()->find(ProtectionSettings::KEY_ARTIFACT_BASE_URL);
        $configured = is_array($setting?->value) ? ($setting->value['value'] ?? null) : null;
        if (is_string($configured) && trim($configured) !== '') {
            return rtrim(trim($configured), '/');
        }

        return rtrim((string) config('app.url'), '/');
    }

    private function isScriptApproved(string $sha256): bool
    {
        $auto = ControlPlaneSetting::query()->find('scripts.auto_allow_run_command_hashes');
        if ($auto && is_array($auto->value) && (bool) ($auto->value['value'] ?? false)) {
            return true;
        }

        $list = ControlPlaneSetting::query()->find('scripts.allowed_sha256');
        $hashes = is_array($list?->value) && is_array($list->value['value'] ?? null) ? $list->value['value'] : [];

        return in_array($sha256, array_map(fn ($h) => strtolower((string) $h), $hashes), true);
    }
}
