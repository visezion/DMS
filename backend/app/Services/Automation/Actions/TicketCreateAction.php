<?php

namespace App\Services\Automation\Actions;

use App\Models\Device;
use App\Models\Helpdesk\Ticket;
use App\Services\Automation\ActionContext;
use App\Services\Automation\ActionResult;
use App\Services\Helpdesk\TicketService;

/** Opens a helpdesk ticket (one per device with per_device). A repeat for the same workflow, key and device adds to the open ticket instead. */
final class TicketCreateAction extends BaseAction
{
    public function key(): string { return 'ticket.create'; }
    public function label(): string { return 'Open a ticket'; }
    public function risk(): string { return 'write'; }
    public function describe(): string { return 'Params: subject, description, priority (low|medium|high|critical), per_device (true = one ticket per device), dedupe_key.'; }

    public function validate(array $params): array
    {
        $errors = $this->requireKeys($params, ['subject']);
        if (isset($params['priority']) && ! isset(Ticket::PRIORITIES[$params['priority']])) {
            $errors[] = 'ticket.create: unknown priority.';
        }

        return $errors;
    }

    public function execute(ActionContext $context): ActionResult
    {
        $tickets = app(TicketService::class);
        $perDevice = (bool) $context->param('per_device', false);
        $targets = $perDevice ? $context->targets() : [($context->targets()[0] ?? null)];
        $ids = [];
        foreach ($targets as $deviceId) {
            $host = $deviceId ? Device::query()->whereKey($deviceId)->value('hostname') : null;
            $key = mb_substr('wf:'.$context->run->workflow_id.':'.(string) $context->param('dedupe_key', $context->stepId()).':'.($deviceId ?? 'none'), 0, 190);
            $existing = Ticket::query()->where('source', 'automation')->where('source_key', $key)->whereIn('status', Ticket::ACTIVE)->orderByDesc('created_at')->first();
            if ($existing) {
                $existing->increment('occurrences');
                $tickets->event($existing, 'occurrence', 'An automation raised the same problem again.', ['run_id' => $context->run->id]);
                $ids[] = $existing->id;
                continue;
            }
            $subject = (string) $context->param('subject').($host && ! str_contains((string) $context->param('subject'), $host) ? " ({$host})" : '');
            $ticket = $tickets->create([
                'subject' => $subject,
                'description' => (string) $context->param('description', '')."\n\n(Opened by automation run ".$context->run->id.'.)',
                'type' => 'incident', 'priority' => (string) $context->param('priority', 'medium'),
                'category' => 'Automation', 'device_id' => $deviceId,
            ], null, 'automation', $key, $context->run->tenant_id);
            $ids[] = $ticket->id;
        }

        return ActionResult::done(['ticket_ids' => $ids, 'ticket_id' => $ids[0] ?? null], count($ids).' ticket(s) opened or updated.');
    }

    public function simulate(ActionContext $context): ActionResult
    {
        return ActionResult::done(['simulated' => true, 'ticket_id' => null, 'ticket_ids' => [], 'would' => 'open ticket: '.mb_substr((string) $context->param('subject', ''), 0, 120)], 'Dry run: no ticket opened.');
    }
}
