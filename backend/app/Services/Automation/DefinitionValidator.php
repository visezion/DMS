<?php

namespace App\Services\Automation;

use App\Integrations\EventCatalog;
use Cron\CronExpression;

/** Checks the shape and the safety of a workflow definition. Pure: no database. */
final class DefinitionValidator
{
    public function __construct(private readonly ActionRegistry $actions)
    {
    }

    /**
     * Structure only (enough to save a draft).
     *
     * @param  array<string,mixed>  $def
     * @return list<string>
     */
    public function validate(array $def): array
    {
        $errors = [];
        $trigger = $def['trigger'] ?? null;
        if (! is_array($trigger)) {
            return ['A workflow needs a trigger.'];
        }
        $type = $trigger['type'] ?? null;
        if (! in_array($type, ['manual', 'schedule', 'event'], true)) {
            $errors[] = 'The trigger type must be manual, schedule or event.';
        }
        if ($type === 'schedule') {
            $cron = (string) ($trigger['cron'] ?? '');
            if ($cron === '' || ! CronExpression::isValidExpression($cron)) {
                $errors[] = 'The schedule needs a valid cron expression (five fields, for example "0 2 * * 0").';
            }
        }
        if ($type === 'event' && ! EventCatalog::isKnown((string) ($trigger['event'] ?? ''))) {
            $errors[] = 'The trigger event is not one of the known DMS events.';
        }
        $errors = array_merge($errors, Conditions::validate($trigger['conditions'] ?? null, 'trigger'));

        $limits = (array) ($def['limits'] ?? []);
        foreach (['max_devices' => [1, (int) config('automation.max_devices_per_run', 200)], 'stop_on_error_percent' => [1, 100], 'max_errors' => [1, 1000], 'max_active_runs' => [1, 50], 'run_timeout_minutes' => [5, 20160]] as $key => [$min, $max]) {
            if (isset($limits[$key]) && (! is_numeric($limits[$key]) || $limits[$key] < $min || $limits[$key] > $max)) {
                $errors[] = "limits.{$key} must be between {$min} and {$max}.";
            }
        }

        $steps = $def['steps'] ?? null;
        if (! is_array($steps) || $steps === []) {
            return array_merge($errors, ['A workflow needs at least one step.']);
        }
        if (count($steps) > (int) config('automation.max_steps_per_workflow', 40)) {
            $errors[] = 'A workflow can have at most '.config('automation.max_steps_per_workflow', 40).' steps.';
        }
        $ids = [];
        foreach ($steps as $i => $step) {
            $id = is_array($step) ? (string) ($step['id'] ?? '') : '';
            if (preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $id) !== 1) {
                $errors[] = 'Step '.($i + 1).': the id must be 1 to 40 lower-case letters, digits, "-" or "_".';
                continue;
            }
            if (isset($ids[$id])) {
                $errors[] = "Step id \"{$id}\" is used twice.";
            }
            $ids[$id] = $i;
        }
        foreach ($steps as $i => $step) {
            if (! is_array($step)) {
                continue;
            }
            $id = (string) ($step['id'] ?? '#'.($i + 1));
            $action = (string) ($step['action'] ?? '');
            if (! $this->actions->has($action)) {
                $errors[] = "Step \"{$id}\": unknown action \"{$action}\".";
                continue;
            }
            $params = $step['params'] ?? [];
            if (! is_array($params)) {
                $errors[] = "Step \"{$id}\": params must be an object.";
                continue;
            }
            foreach ($this->actions->get($action)->validate($params) as $problem) {
                $errors[] = "Step \"{$id}\": {$problem}";
            }
            $errors = array_merge($errors, Conditions::validate($step['when'] ?? null, "Step \"{$id}\" when"));
            $retries = (int) ($step['retries'] ?? 0);
            if ($retries < 0 || $retries > (int) config('automation.max_retries', 5)) {
                $errors[] = "Step \"{$id}\": retries must be between 0 and ".config('automation.max_retries', 5).'.';
            }
            if (isset($step['timeout_minutes']) && ((int) $step['timeout_minutes'] < 1 || (int) $step['timeout_minutes'] > 20160)) {
                $errors[] = "Step \"{$id}\": timeout_minutes must be between 1 and 20160.";
            }
            $onError = (string) ($step['on_error'] ?? 'stop');
            if (! in_array($onError, ['stop', 'continue'], true) && ! (str_starts_with($onError, 'goto:') && isset($ids[substr($onError, 5)]))) {
                $errors[] = "Step \"{$id}\": on_error must be stop, continue or goto:<step id>.";
            }
            foreach (['then', 'else'] as $branch) {
                $target = $params[$branch] ?? null;
                if ($action === 'condition' && $target !== null && $target !== '' && $target !== 'end' && ! isset($ids[(string) $target])) {
                    $errors[] = "Step \"{$id}\": {$branch} points to a step that does not exist.";
                }
            }
        }

        return $errors;
    }

    /**
     * What stops a workflow from being published (or run live): changing actions without a human gate.
     *
     * @param  array<string,mixed>  $def
     * @return list<string>
     */
    public function safetyProblems(array $def, bool $preApproved): array
    {
        if ($preApproved) {
            return [];
        }
        $approved = false;
        $errors = [];
        foreach ((array) ($def['steps'] ?? []) as $step) {
            $action = (string) ($step['action'] ?? '');
            if (! $this->actions->has($action)) {
                continue;
            }
            if ($action === 'approval.require') {
                $approved = true;
            } elseif ($this->actions->get($action)->risk() === 'change' && ! $approved) {
                $errors[] = 'Step "'.($step['id'] ?? '?').'" ('.$action.') changes protection, power, software or updates, so an "approval.require" step must come before it, or a platform administrator must mark the workflow pre-approved.';
            }
        }

        return $errors;
    }
}
