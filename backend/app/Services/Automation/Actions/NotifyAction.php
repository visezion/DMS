<?php

namespace App\Services\Automation\Actions;

use App\Integrations\EventCatalog;
use App\Services\Automation\ActionContext;
use App\Services\Automation\ActionResult;
use App\Services\Integrations\NotificationRouter;

/** Sends a message through the Notification routing the administrator set up (email, webhook, syslog). */
final class NotifyAction extends BaseAction
{
    public function key(): string { return 'notify'; }
    public function label(): string { return 'Send a notification'; }
    public function risk(): string { return 'notify'; }
    public function describe(): string { return 'Publishes an "automation.notice" event to the connectors routed for it. Params: title, message, severity (info|warning|critical).'; }

    public function validate(array $params): array
    {
        $errors = $this->requireKeys($params, ['title']);
        if (isset($params['severity']) && ! in_array($params['severity'], ['info', 'warning', 'critical'], true)) {
            $errors[] = 'notify: severity must be info, warning or critical.';
        }

        return $errors;
    }

    public function execute(ActionContext $context): ActionResult
    {
        $severity = in_array($context->param('severity'), ['info', 'warning', 'critical'], true) ? (string) $context->param('severity') : 'info';
        $created = app(NotificationRouter::class)->publish(
            EventCatalog::AUTOMATION_NOTICE, $severity,
            mb_substr((string) $context->param('title', 'Automation notice'), 0, 200),
            mb_substr((string) $context->param('message', ''), 0, 2000),
            ['workflow_run_id' => $context->run->id, 'workflow_id' => $context->run->workflow_id, 'devices' => count($context->deviceIds)],
            $context->idempotencyKey(), $context->run->tenant_id,
        );

        return ActionResult::done(['routed_to' => $created], $created > 0 ? "Notification queued for {$created} destination(s)." : 'No destination is routed for automation notices; nothing was sent.');
    }

    public function simulate(ActionContext $context): ActionResult
    {
        return ActionResult::done(['simulated' => true, 'would' => 'notify: '.mb_substr((string) $context->param('title', ''), 0, 120)], 'Dry run: no notification sent.');
    }
}
