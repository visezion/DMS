<?php

namespace App\Services\Helpdesk;

use App\Models\ApprovalRequest;
use App\Models\Assets\Asset;
use App\Models\Device;
use App\Models\Helpdesk\KbArticle;
use App\Models\Helpdesk\Ticket;
use App\Models\Helpdesk\TicketAttachment;
use App\Models\Helpdesk\TicketComment;
use App\Models\Helpdesk\TicketEvent;
use App\Models\Identity\DirectoryUser;
use App\Models\User;
use App\Services\Uploads\SecureUploadStore;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ticket lifecycle: creation (with SLA due times), workflow transitions, comments, assignment, links, attachments and the
 * change-approval gate (ApprovalRequest). Every step appends to ticket_events.
 *
 * AI guardrail: an AI assistant may only DRAFT (addAiDraft: internal, flagged, never sent to the requester) and summarise.
 * Closing, resolving, cancelling and approving need a human actor; passing $viaAi = true to those methods is refused.
 */
class TicketService
{
    /** Allowed status moves. */
    public const FLOW = [
        'new' => ['open', 'pending', 'resolved', 'cancelled'],
        'open' => ['pending', 'resolved', 'cancelled'],
        'pending' => ['open', 'resolved', 'cancelled'],
        'resolved' => ['open', 'closed'],
        'closed' => ['open'],
        'cancelled' => ['open'],
    ];

    public function __construct(private readonly SlaService $sla)
    {
    }

    /**
     * @param  array<string,mixed>  $data  subject, description, type, priority, category, requester_*, device_id, asset_id, team, assignee_user_id
     */
    public function create(array $data, ?User $actor = null, string $source = 'admin', ?string $sourceKey = null, ?string $tenantId = null): Ticket
    {
        $type = isset(Ticket::TYPES[$data['type'] ?? '']) ? $data['type'] : 'incident';
        $priority = isset(Ticket::PRIORITIES[$data['priority'] ?? '']) ? $data['priority'] : 'medium';
        [$deviceId, $assetId] = $this->resolveLinks($data['device_id'] ?? null, $data['asset_id'] ?? null);
        $requester = $this->resolveRequester($data);

        for ($attempt = 0; ; $attempt++) {
            try {
                return DB::transaction(function () use ($data, $actor, $source, $sourceKey, $tenantId, $type, $priority, $deviceId, $assetId, $requester): Ticket {
                    $ticket = new Ticket([
                        'number' => ((int) Ticket::query()->withoutGlobalScopes()->max('number')) + 1,
                        'type' => $type, 'priority' => $priority, 'status' => 'new',
                        'subject' => mb_substr(trim((string) $data['subject']), 0, 255),
                        'description' => isset($data['description']) ? mb_substr((string) $data['description'], 0, 20000) : null,
                        'category' => $this->nullIfBlank($data['category'] ?? null, 120),
                        'source' => $source, 'source_key' => $sourceKey,
                        'team' => $this->nullIfBlank($data['team'] ?? null, 120),
                        'assignee_user_id' => $data['assignee_user_id'] ?? null,
                        'device_id' => $deviceId, 'asset_id' => $assetId,
                        'created_by' => $actor?->id,
                    ] + $requester);
                    if ($tenantId !== null) {
                        $ticket->tenant_id = $tenantId;
                    }
                    $ticket->created_at = now();
                    $this->sla->applyTargets($ticket);
                    $ticket->save();
                    $this->event($ticket, 'created', 'Ticket created ('.(Ticket::TYPES[$type]).', '.$priority.' priority, via '.$source.').', ['source' => $source], $actor);
                    if ($type === 'change') {
                        $this->requestApproval($ticket, $actor);
                    }

                    return $ticket;
                });
            } catch (QueryException $e) {
                if ($attempt >= 3) {
                    throw $e; // number collision with a concurrent create more than 3 times in a row
                }
            }
        }
    }

    public function transition(Ticket $ticket, string $to, ?User $actor, ?string $note = null, bool $viaAi = false): Ticket
    {
        $this->assertHuman($actor, $viaAi);
        $this->syncApproval($ticket);
        $from = $ticket->status;
        if (! in_array($to, self::FLOW[$from] ?? [], true)) {
            throw new TicketException("A ticket that is {$from} cannot be moved to {$to}.");
        }
        if ($ticket->type === 'change' && in_array($to, ['open', 'resolved'], true) && $this->approvalStatus($ticket) !== 'approved') {
            throw new TicketException('This change needs an approval before work can start or finish.');
        }
        DB::transaction(function () use ($ticket, $to, $from, $actor, $note): void {
            $ticket->status = $to;
            if ($to === 'resolved') {
                $ticket->resolved_at = now();
            } elseif ($to === 'closed') {
                $ticket->closed_at = now();
                $ticket->resolved_at ??= now();
            } elseif ($to === 'cancelled') {
                $ticket->closed_at = now();
            } elseif ($to === 'open' && in_array($from, ['resolved', 'closed', 'cancelled'], true)) {
                $ticket->resolved_at = null;
                $ticket->closed_at = null;
            }
            $this->sla->evaluate($ticket);
            $ticket->save();
            $this->event($ticket, 'status', 'Status changed from '.Ticket::STATUSES[$from].' to '.Ticket::STATUSES[$to].($note ? ': '.$note : '.'), ['from' => $from, 'to' => $to], $actor);
        });

        return $ticket;
    }

    public function comment(Ticket $ticket, string $body, string $visibility, ?User $actor, ?string $authorLabel = null): TicketComment
    {
        $visibility = $visibility === 'public' ? 'public' : 'internal';

        return DB::transaction(function () use ($ticket, $body, $visibility, $actor, $authorLabel): TicketComment {
            $comment = TicketComment::query()->create([
                'id' => (string) Str::orderedUuid(), 'tenant_id' => $ticket->tenant_id, 'ticket_id' => $ticket->id,
                'author_user_id' => $actor?->id, 'author_label' => $actor?->name ?? $authorLabel,
                'visibility' => $visibility, 'body' => mb_substr($body, 0, 20000),
            ]);
            $this->event($ticket, 'comment', ($visibility === 'public' ? 'Public' : 'Internal').' comment added.', ['comment_id' => $comment->id, 'visibility' => $visibility], $actor);
            if ($visibility === 'public' && $actor !== null && $ticket->first_response_at === null) {
                $ticket->first_response_at = now();
                $this->sla->evaluate($ticket);
                $ticket->save();
            }

            return $comment;
        });
    }

    /** An AI assistant's suggested reply: stored internal and flagged, and only a person can publish it. */
    public function addAiDraft(Ticket $ticket, string $body, string $label = 'AI assistant'): TicketComment
    {
        return DB::transaction(function () use ($ticket, $body, $label): TicketComment {
            $comment = TicketComment::query()->create([
                'id' => (string) Str::orderedUuid(), 'tenant_id' => $ticket->tenant_id, 'ticket_id' => $ticket->id,
                'author_user_id' => null, 'author_label' => $label.' (draft)', 'visibility' => 'internal',
                'body' => mb_substr($body, 0, 20000), 'ai_draft' => true,
            ]);
            $this->event($ticket, 'ai_draft', 'AI draft added for review. It is internal and not sent to the requester.', ['comment_id' => $comment->id], null, $label);

            return $comment;
        });
    }

    public function publishDraft(Ticket $ticket, TicketComment $draft, User $actor): TicketComment
    {
        if (! $draft->ai_draft || $draft->ticket_id !== $ticket->id) {
            throw new TicketException('That is not an AI draft on this ticket.');
        }
        $draft->update(['visibility' => 'public', 'ai_draft' => false, 'author_user_id' => $actor->id, 'author_label' => $actor->name]);
        $this->event($ticket, 'comment', 'AI draft reviewed and published by '.$actor->name.'.', ['comment_id' => $draft->id, 'visibility' => 'public'], $actor);
        if ($ticket->first_response_at === null) {
            $ticket->first_response_at = now();
            $this->sla->evaluate($ticket);
            $ticket->save();
        }

        return $draft;
    }

    public function assign(Ticket $ticket, ?int $userId, ?string $team, ?User $actor): void
    {
        $assignee = $userId ? User::query()->find($userId) : null;
        $team = $this->nullIfBlank($team, 120);
        if ($ticket->assignee_user_id === $assignee?->id && $ticket->team === $team) {
            return;
        }
        DB::transaction(function () use ($ticket, $assignee, $team, $actor): void {
            $ticket->assignee_user_id = $assignee?->id;
            $ticket->team = $team;
            if ($ticket->status === 'new' && $assignee !== null) {
                $ticket->status = 'open';
            }
            $ticket->save();
            $this->event($ticket, 'assigned', $assignee ? "Assigned to {$assignee->name}".($team ? " ({$team})" : '').'.' : ($team ? "Assigned to team {$team}." : 'Unassigned.'), ['assignee' => $assignee?->id, 'team' => $team], $actor);
        });
    }

    public function setPriority(Ticket $ticket, string $priority, ?User $actor): void
    {
        if (! isset(Ticket::PRIORITIES[$priority]) || $ticket->priority === $priority) {
            return;
        }
        DB::transaction(function () use ($ticket, $priority, $actor): void {
            $from = $ticket->priority;
            $ticket->priority = $priority;
            $this->sla->applyTargets($ticket);
            $this->sla->evaluate($ticket);
            $ticket->save();
            $this->event($ticket, 'priority', "Priority changed from {$from} to {$priority}. SLA due times were recalculated.", ['from' => $from, 'to' => $priority], $actor);
        });
    }

    public function linkDevice(Ticket $ticket, ?string $deviceId, ?string $assetId, ?User $actor): void
    {
        [$d, $a] = $this->resolveLinks($deviceId, $assetId);
        $ticket->forceFill(['device_id' => $d, 'asset_id' => $a])->save();
        $this->event($ticket, 'linked', $d || $a ? 'Linked device/asset updated.' : 'Device/asset link removed.', ['device_id' => $d, 'asset_id' => $a], $actor);
    }

    public function linkArticle(Ticket $ticket, KbArticle $article, ?User $actor): void
    {
        if ($ticket->articles()->where('kb_articles.id', $article->id)->exists()) {
            return;
        }
        $ticket->articles()->attach($article->id, ['created_at' => now()]);
        $this->event($ticket, 'kb', 'Knowledge base article linked: '.$article->title.'.', ['article_id' => $article->id], $actor);
    }

    public function unlinkArticle(Ticket $ticket, KbArticle $article, ?User $actor): void
    {
        $ticket->articles()->detach($article->id);
        $this->event($ticket, 'kb', 'Knowledge base article unlinked: '.$article->title.'.', ['article_id' => $article->id], $actor);
    }

    public function attach(Ticket $ticket, UploadedFile $file, ?User $actor): TicketAttachment
    {
        $original = mb_substr(preg_replace('/[^\p{L}\p{N}._ -]/u', '_', $file->getClientOriginalName()) ?? 'file', 0, 200);
        $stored = app(SecureUploadStore::class)->storePrivateFile($file, 'ticket-attachments');
        $attachment = TicketAttachment::query()->create([
            'id' => (string) Str::orderedUuid(), 'tenant_id' => $ticket->tenant_id, 'ticket_id' => $ticket->id,
            'original_name' => $original, 'stored_name' => $stored['stored_name'], 'mime' => $stored['mime'],
            'size_bytes' => $stored['size'], 'uploaded_by' => $actor?->id,
        ]);
        $this->event($ticket, 'attachment', "Attachment added: {$original}.", ['attachment_id' => $attachment->id], $actor);

        return $attachment;
    }

    /** Opens an approval for a change ticket (reuses ApprovalRequest, so it also appears in the approvals list). */
    public function requestApproval(Ticket $ticket, ?User $actor): ApprovalRequest
    {
        $approval = ApprovalRequest::query()->create([
            'id' => (string) Str::uuid(), 'tenant_id' => $ticket->tenant_id, 'request_type' => 'change_request',
            'request_ref_id' => $ticket->id, 'risk_level' => in_array($ticket->priority, ['critical', 'high'], true) ? 'high' : 'low',
            'reason' => 'Change '.$ticket->reference().': '.$ticket->subject, 'requested_by' => $actor?->id,
            'required_role' => 'helpdesk.manage', 'status' => 'pending', 'expires_at' => now()->addDays(14),
        ]);
        $ticket->forceFill(['approval_request_id' => $approval->id])->save();
        $this->event($ticket, 'approval', 'Approval requested for this change.', ['approval_id' => $approval->id], $actor);

        return $approval;
    }

    public function decideChange(Ticket $ticket, bool $approve, ?User $actor, ?string $note = null, bool $viaAi = false): void
    {
        $this->assertHuman($actor, $viaAi);
        $approval = $ticket->approval_request_id ? ApprovalRequest::query()->find($ticket->approval_request_id) : null;
        if ($approval === null || $approval->status !== 'pending') {
            throw new TicketException('There is no pending approval on this ticket.');
        }
        if ($approval->requested_by !== null && (int) $approval->requested_by === (int) $actor->id) {
            throw new TicketException('A change cannot be approved by the person who requested it.');
        }
        DB::transaction(function () use ($ticket, $approval, $approve, $actor, $note): void {
            $approval->update(['status' => $approve ? 'approved' : 'rejected', 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note]);
            $this->event($ticket, 'approval', 'Change '.($approve ? 'approved' : 'rejected').' by '.$actor->name.($note ? ': '.$note : '.'), ['approval_id' => $approval->id], $actor);
            if (! $approve && $ticket->isActive()) {
                $ticket->update(['status' => 'cancelled', 'closed_at' => now()]);
                $this->event($ticket, 'status', 'Status changed to Cancelled because the change was rejected.', ['to' => 'cancelled'], $actor);
            }
        });
    }

    public function approvalStatus(Ticket $ticket): ?string
    {
        return $ticket->approval_request_id ? ApprovalRequest::query()->whereKey($ticket->approval_request_id)->value('status') : null;
    }

    /** A decision taken elsewhere (the approvals API) is noticed here: a rejected change is cancelled. */
    private function syncApproval(Ticket $ticket): void
    {
        if ($ticket->type === 'change' && $ticket->isActive() && $this->approvalStatus($ticket) === 'rejected') {
            $ticket->update(['status' => 'cancelled', 'closed_at' => now()]);
            $this->event($ticket, 'status', 'Status changed to Cancelled because the change was rejected.', ['to' => 'cancelled'], null);
        }
    }

    /** @param array<string,mixed> $details */
    public function event(Ticket $ticket, string $type, string $summary, array $details = [], ?User $actor = null, ?string $label = null): TicketEvent
    {
        return TicketEvent::query()->create([
            'id' => (string) Str::orderedUuid(), 'tenant_id' => $ticket->tenant_id, 'ticket_id' => $ticket->id,
            'type' => $type, 'summary' => mb_substr($summary, 0, 500), 'details' => $details === [] ? null : $details,
            'actor_user_id' => $actor?->id, 'actor_label' => $actor?->name ?? $label ?? 'DMS', 'created_at' => now(),
        ]);
    }

    private function assertHuman(?User $actor, bool $viaAi): void
    {
        if ($viaAi || $actor === null) {
            throw new TicketException('Closing, resolving, cancelling and approving need a person. An AI assistant may only draft and summarise.');
        }
    }

    /** @return array{0:?string,1:?string} */
    private function resolveLinks(?string $deviceId, ?string $assetId): array
    {
        $device = $deviceId ? Device::query()->find($deviceId) : null;
        $asset = $assetId ? Asset::query()->find($assetId) : null;
        if ($device !== null && $asset === null) {
            $asset = Asset::query()->where('device_id', $device->id)->first();
        }
        if ($asset !== null && $device === null && $asset->device_id !== null) {
            $device = Device::query()->find($asset->device_id);
        }

        return [$device?->id, $asset?->id];
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function resolveRequester(array $data): array
    {
        $person = null;
        if (! empty($data['requester_directory_user_id'])) {
            $person = DirectoryUser::query()->find($data['requester_directory_user_id']);
        }
        $email = $this->nullIfBlank($data['requester_email'] ?? null, 255);
        if ($person === null && $email !== null) {
            // Silent match only: callers never learn whether an address is in the directory.
            $person = DirectoryUser::query()->whereRaw('lower(email) = ?', [mb_strtolower($email)])->first();
        }

        return [
            'requester_directory_user_id' => $person?->id,
            'requester_name' => $this->nullIfBlank($data['requester_name'] ?? null, 190) ?? ($person ? ($person->display_name ?: $person->username) : null),
            'requester_email' => $email ?? $person?->email,
        ];
    }

    private function nullIfBlank(mixed $v, int $max): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : mb_substr($v, 0, $max);
    }
}
