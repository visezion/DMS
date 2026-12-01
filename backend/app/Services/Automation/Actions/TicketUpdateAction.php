<?php

namespace App\Services\Automation\Actions;

use App\Models\Helpdesk\Ticket;
use App\Services\Automation\ActionContext;
use App\Services\Automation\ActionResult;
use App\Services\Helpdesk\TicketException;
use App\Services\Helpdesk\TicketService;

/**
 * ticket.comment / ticket.resolve / ticket.escalate on the ticket an earlier step opened (param "ticket_id",
 * usually "{{ steps.open.ticket_id }}"). Resolving needs a person (helpdesk rule): the person who started or approved the
 * run is the actor. With nobody attached, a comment is added instead and the ticket stays open.
 */
final class TicketUpdateAction extends BaseAction
{
    public function __construct(private readonly string $mode)
    {
    }

    public function key(): string { return 'ticket.'.$this->mode; }
    public function label(): string { return ['comment' => 'Comment on the ticket', 'resolve' => 'Resolve the ticket', 'escalate' => 'Escalate the ticket'][$this->mode]; }
    public function risk(): string { return 'write'; }
    public function describe(): string { return 'Params: ticket_id, '.($this->mode === 'escalate' ? 'priority (default critical), ' : '').'note.'; }

    public function validate(array $params): array
    {
        return $this->requireKeys($params, ['ticket_id']);
    }

    public function execute(ActionContext $context): ActionResult
    {
        $ticket = $context->param('ticket_id') ? Ticket::query()->find((string) $context->param('ticket_id')) : null;
        if (! $ticket) {
            return ActionResult::done(['skipped' => true], 'No ticket to update.');
        }
        $tickets = app(TicketService::class);
        $note = mb_substr((string) $context->param('note', ''), 0, 1000);
        $prefix = 'Automation run '.$context->run->id.': ';

        if ($this->mode === 'comment') {
            $tickets->comment($ticket, $prefix.$note, 'internal', null, 'Automation');

            return ActionResult::done(['ticket_id' => $ticket->id], 'Comment added.');
        }
        if ($this->mode === 'escalate') {
            $priority = isset(Ticket::PRIORITIES[$context->param('priority')]) ? (string) $context->param('priority') : 'critical';
            $tickets->setPriority($ticket, $priority, null);
            $tickets->comment($ticket, $prefix.'escalated. '.$note, 'internal', null, 'Automation');

            return ActionResult::done(['ticket_id' => $ticket->id, 'priority' => $priority], 'Ticket escalated to '.$priority.'.');
        }

        $actor = $context->humanActor();
        if ($actor === null) {
            $tickets->comment($ticket, $prefix.'the checks passed, so this can be resolved. (A person must resolve tickets.) '.$note, 'internal', null, 'Automation');

            return ActionResult::done(['ticket_id' => $ticket->id, 'resolved' => false], 'Left open for a person to resolve: no person is attached to this run.');
        }
        try {
            if ($ticket->status === 'new') {
                $tickets->transition($ticket, 'open', $actor, 'Automation verified the fix.');
            }
            $tickets->transition($ticket->refresh(), 'resolved', $actor, trim($prefix.$note));
        } catch (TicketException $e) {
            return ActionResult::failed($e->getMessage(), false);
        }

        return ActionResult::done(['ticket_id' => $ticket->id, 'resolved' => true], 'Ticket resolved.');
    }

    public function simulate(ActionContext $context): ActionResult
    {
        return ActionResult::done(['simulated' => true, 'would' => $this->label()], 'Dry run: ticket not changed.');
    }
}
