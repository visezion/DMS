<?php

namespace App\Services\Automation;

/**
 * A typed action a workflow step can call. Actions only call EXISTING services; they never reach around them.
 *
 * risk: read (no change), notify (sends a message), write (creates helpdesk records), change (protection, power, software,
 * updates). A workflow with a "change" action needs an approval step unless it was explicitly marked pre-approved.
 */
interface WorkflowAction
{
    public function key(): string;

    public function label(): string;

    public function risk(): string;

    /** One-line help shown in the editor. */
    public function describe(): string;

    /** @param array<string,mixed> $params @return list<string> problems */
    public function validate(array $params): array;

    /** Called (repeatedly while it returns waiting) by the engine. Must be idempotent per ActionContext::idempotencyKey(). */
    public function execute(ActionContext $context): ActionResult;

    /** Dry run: say what would happen. Must not change anything. */
    public function simulate(ActionContext $context): ActionResult;

    /** True when execute() is read-only and may run for real in a dry run (it then informs later simulated steps). */
    public function safeInDryRun(): bool;
}
