<?php

namespace App\Services\Automation;

use App\Models\Automation\AutomationRun;
use App\Models\User;

/** Everything an action may know about the step it is executing. */
final class ActionContext
{
    /**
     * @param  array<string,mixed>  $params  already rendered ({{ }} resolved)
     * @param  array<string,mixed>  $state  persisted state of this step from a previous call
     * @param  array<string,mixed>  $step  the step definition
     * @param  list<string>  $deviceIds
     */
    public function __construct(
        public readonly AutomationRun $run,
        public readonly array $step,
        public readonly array $params,
        public readonly array $state,
        public readonly array $deviceIds,
        public readonly bool $dryRun,
    ) {
    }

    public function stepId(): string
    {
        return (string) $this->step['id'];
    }

    public function param(string $key, mixed $default = null): mixed
    {
        return $this->params[$key] ?? $default;
    }

    /** Devices the step should act on: the step's own device_ids parameter, else the run's devices. @return list<string> */
    public function targets(): array
    {
        $own = $this->params['device_ids'] ?? null;
        if (is_array($own)) {
            return array_values(array_unique(array_filter($own, fn ($v) => is_string($v) && $v !== '')));
        }

        return $this->deviceIds;
    }

    /** Key that makes a side effect of this step safe to repeat. */
    public function idempotencyKey(string $suffix = ''): string
    {
        return mb_substr('wf:'.$this->run->id.':'.$this->stepId().($suffix !== '' ? ':'.$suffix : ''), 0, 120);
    }

    /** The person who started or approved the run (never an AI): used to attribute actions and where a human actor is mandatory. */
    public function humanActorId(): ?int
    {
        return $this->run->approved_by ?? $this->run->started_by;
    }

    public function humanActor(): ?User
    {
        $id = $this->humanActorId();

        return $id ? User::query()->find($id) : null;
    }

    /** @return array<string,mixed> */
    public function context(): array
    {
        return (array) $this->run->context;
    }
}
