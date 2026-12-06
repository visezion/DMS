<?php

namespace App\Support\Protection;

/**
 * Turns the maintenance task fields of the web forms (ad-hoc maintenance and schedules share them) into the task
 * intents MaintenanceTaskBuilder::normalize() validates, and back again for editing.
 *
 *   task_packages[]            package version ids to install
 *   task_script                an approved PowerShell script
 *   task_script_run_as         default | elevated | system
 *   task_script_timeout        30-3600 seconds
 *   task_inventory             refresh the software inventory at the end
 *   task_continue_on_error     keep going when a task fails (applies to every task of the request)
 */
final class MaintenanceInput
{
    /**
     * @param  array<string,mixed>  $input
     * @return list<array<string,mixed>>
     */
    public static function tasks(array $input): array
    {
        $continue = filter_var($input['task_continue_on_error'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $tasks = [];

        foreach ((array) ($input['task_packages'] ?? []) as $versionId) {
            if (is_string($versionId) && trim($versionId) !== '') {
                $tasks[] = ['type' => 'package', 'package_version_id' => strtolower(trim($versionId)), 'action' => 'install', 'continue_on_error' => $continue];
            }
        }

        $script = $input['task_script'] ?? null;
        if (is_string($script) && trim($script) !== '') {
            $runAs = (string) ($input['task_script_run_as'] ?? 'system');
            $timeout = $input['task_script_timeout'] ?? 300;
            $tasks[] = [
                'type' => 'script',
                'script' => $script,
                'run_as' => $runAs === '' ? 'system' : $runAs,
                'timeout_seconds' => is_numeric($timeout) ? (int) $timeout : 300,
                'continue_on_error' => $continue,
            ];
        }

        if (filter_var($input['task_inventory'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $tasks[] = ['type' => 'inventory', 'continue_on_error' => $continue];
        }

        return $tasks;
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array{title:string,message:string}|null  null when both fields are empty (the service default applies)
     */
    public static function notify(array $input, string $titleKey, string $messageKey): ?array
    {
        $title = trim((string) ($input[$titleKey] ?? ''));
        $message = trim((string) ($input[$messageKey] ?? ''));
        if ($title === '' && $message === '') {
            return null;
        }

        return [
            'title' => $title !== '' ? $title : 'Scheduled maintenance',
            'message' => $message !== '' ? $message : 'This computer will restart for maintenance.',
        ];
    }

    /**
     * Form values for a stored list of task intents (edit form).
     *
     * @param  list<array<string,mixed>>|null  $tasks
     * @return array<string,mixed>
     */
    public static function values(?array $tasks): array
    {
        $values = ['task_packages' => [], 'task_script' => '', 'task_script_run_as' => 'system', 'task_script_timeout' => 300, 'task_inventory' => false, 'task_continue_on_error' => false];

        foreach ((array) $tasks as $task) {
            if (! is_array($task)) {
                continue;
            }
            $values['task_continue_on_error'] = $values['task_continue_on_error'] || (bool) ($task['continue_on_error'] ?? false);
            switch ($task['type'] ?? null) {
                case 'package':
                    $values['task_packages'][] = (string) ($task['package_version_id'] ?? '');
                    break;
                case 'script':
                    $values['task_script'] = (string) ($task['script'] ?? '');
                    $values['task_script_run_as'] = (string) ($task['run_as'] ?? 'system');
                    $values['task_script_timeout'] = (int) ($task['timeout_seconds'] ?? 300);
                    break;
                case 'inventory':
                    $values['task_inventory'] = true;
                    break;
            }
        }

        return $values;
    }

    /**
     * One line per task for read-only lists.
     *
     * @param  list<array<string,mixed>>|null  $tasks
     * @param  array<string,string>  $packageLabels  package version id => "Name version"
     * @return list<string>
     */
    public static function describe(?array $tasks, array $packageLabels = []): array
    {
        $lines = [];
        foreach ((array) $tasks as $task) {
            if (! is_array($task)) {
                continue;
            }
            $suffix = ($task['continue_on_error'] ?? false) ? ' (continues on error)' : '';
            $lines[] = match ($task['type'] ?? null) {
                'package' => 'Install '.($packageLabels[(string) ($task['package_version_id'] ?? '')] ?? 'package version '.substr((string) ($task['package_version_id'] ?? ''), 0, 8)).$suffix,
                'script' => 'Run approved script as '.($task['run_as'] ?? 'system').', timeout '.(int) ($task['timeout_seconds'] ?? 300).' s'.$suffix,
                'inventory' => 'Refresh the software inventory'.$suffix,
                default => 'Unknown task',
            };
        }

        return $lines;
    }
}
