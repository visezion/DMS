<?php

namespace App\Services\Automation\Actions;

use App\Services\Automation\ActionContext;
use App\Services\Automation\ActionResult;
use App\Services\Automation\WorkflowAction;

abstract class BaseAction implements WorkflowAction
{
    public function validate(array $params): array
    {
        return [];
    }

    public function safeInDryRun(): bool
    {
        return false;
    }

    public function simulate(ActionContext $context): ActionResult
    {
        $n = count($context->targets());

        return ActionResult::done(['simulated' => true, 'would' => $this->label().($n > 0 ? " on {$n} device(s)" : '')], 'Dry run: '.$this->label().' was not executed.', $n, 0);
    }

    /** @param array<string,mixed> $params @param list<string> $required @return list<string> */
    protected function requireKeys(array $params, array $required): array
    {
        $errors = [];
        foreach ($required as $key) {
            if (! isset($params[$key]) || $params[$key] === '' || $params[$key] === []) {
                $errors[] = $this->key().": parameter \"{$key}\" is required.";
            }
        }

        return $errors;
    }
}
