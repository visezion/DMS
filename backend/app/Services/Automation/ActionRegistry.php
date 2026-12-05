<?php

namespace App\Services\Automation;

use App\Services\Automation\Actions\DeviceVerifyAction;
use App\Services\Automation\Actions\FindOfflineDevicesAction;
use App\Services\Automation\Actions\FlowActions;
use App\Services\Automation\Actions\NotifyAction;
use App\Services\Automation\Actions\PackageDeployAction;
use App\Services\Automation\Actions\PatchRunAction;
use App\Services\Automation\Actions\ProtectionCommandAction;
use App\Services\Automation\Actions\TicketCreateAction;
use App\Services\Automation\Actions\TicketUpdateAction;

/**
 * The only way a workflow acts: a closed registry of typed actions. A step naming anything else is rejected when the workflow is
 * saved and again when it runs. There is no "run this script" or "call this URL" action, and AI has no entry here.
 */
final class ActionRegistry
{
    /** @var array<string,WorkflowAction> */
    private array $actions = [];

    public function __construct()
    {
        foreach ([
            new NotifyAction(), new TicketCreateAction(),
            new TicketUpdateAction('comment'), new TicketUpdateAction('resolve'), new TicketUpdateAction('escalate'),
            new PatchRunAction(), new PackageDeployAction(), new DeviceVerifyAction(), new FindOfflineDevicesAction(),
            new FlowActions('wait'), new FlowActions('condition'), new FlowActions('end'), new FlowActions('approval'),
        ] as $action) {
            $this->register($action);
        }
        foreach (array_keys(ProtectionCommandAction::VARIANTS) as $variant) {
            $this->register(new ProtectionCommandAction($variant));
        }
    }

    public function register(WorkflowAction $action): void
    {
        $this->actions[$action->key()] = $action;
    }

    public function has(string $key): bool
    {
        return isset($this->actions[$key]);
    }

    public function get(string $key): WorkflowAction
    {
        return $this->actions[$key] ?? throw new \InvalidArgumentException("Unknown workflow action [{$key}].");
    }

    /** @return array<string,WorkflowAction> */
    public function all(): array
    {
        ksort($this->actions);

        return $this->actions;
    }
}
