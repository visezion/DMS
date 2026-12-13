<?php

namespace App\Http\Controllers\Web\Helpdesk;

use App\Http\Controllers\Controller;
use App\Models\Assets\Asset;
use App\Models\ApprovalRequest;
use App\Models\Device;
use App\Models\DeviceHealthScore;
use App\Models\DeviceProtectionState;
use App\Models\Helpdesk\KbArticle;
use App\Models\Helpdesk\Ticket;
use App\Models\Helpdesk\TicketAttachment;
use App\Models\Helpdesk\TicketComment;
use App\Models\Identity\DirectoryUser;
use App\Models\User;
use App\Services\Helpdesk\TicketException;
use App\Services\Helpdesk\TicketService;
use App\Services\Security\ActionConfirmation;
use App\Services\Uploads\SecureUploadStore;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Ticket list, creation and the ticket page with its actions. */
class TicketController extends Controller
{
    public function __construct(private readonly TicketService $tickets)
    {
    }

    public function index(Request $request): View
    {
        $f = [
            'q' => trim((string) $request->query('q', '')), 'status' => (string) $request->query('status', 'active'),
            'priority' => (string) $request->query('priority', ''), 'type' => (string) $request->query('type', ''),
            'who' => (string) $request->query('who', ''),
        ];
        $query = Ticket::query()
            ->when($f['q'] !== '', function ($b) use ($f) {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $f['q']).'%';
                $b->where(fn ($w) => $w->where('subject', 'like', $like)->orWhere('requester_name', 'like', $like)->orWhere('requester_email', 'like', $like)
                    ->when(ctype_digit(ltrim(strtoupper($f['q']), 'TKT-')) && ltrim(strtoupper($f['q']), 'TKT-') !== '', fn ($x) => $x->orWhere('number', (int) ltrim(strtoupper($f['q']), 'TKT-'))));
            })
            ->when($f['status'] === 'active', fn ($b) => $b->whereIn('status', Ticket::ACTIVE))
            ->when(isset(Ticket::STATUSES[$f['status']]), fn ($b) => $b->where('status', $f['status']))
            ->when($f['status'] === 'breached', fn ($b) => $b->where(fn ($w) => $w->where('resolve_breached', true)->orWhere('response_breached', true)))
            ->when(isset(Ticket::PRIORITIES[$f['priority']]), fn ($b) => $b->where('priority', $f['priority']))
            ->when(isset(Ticket::TYPES[$f['type']]), fn ($b) => $b->where('type', $f['type']))
            ->when($f['who'] === 'mine', fn ($b) => $b->where('assignee_user_id', $request->user()->id))
            ->when($f['who'] === 'unassigned', fn ($b) => $b->whereNull('assignee_user_id'))
            ->orderByRaw("case priority when 'critical' then 0 when 'high' then 1 when 'medium' then 2 else 3 end")->orderByDesc('created_at');

        $tickets = $query->paginate(30)->withQueryString();
        $names = User::query()->whereIn('id', $tickets->pluck('assignee_user_id')->filter()->unique())->pluck('name', 'id');

        return view('admin.helpdesk.index', ['tickets' => $tickets, 'f' => $f, 'names' => $names, 'can' => $this->can($request)]);
    }

    public function create(Request $request): View
    {
        $device = $request->query('device') ? Device::query()->find((string) $request->query('device')) : null;
        $asset = $request->query('asset') ? Asset::query()->find((string) $request->query('asset')) : null;

        return view('admin.helpdesk.create', [
            'device' => $device, 'asset' => $asset, 'people' => $this->people(),
            'devices' => Device::query()->orderBy('hostname')->limit(500)->get(['id', 'hostname']),
            'assets' => Asset::query()->orderBy('asset_tag')->limit(500)->get(['id', 'asset_tag', 'name']),
            'technicians' => $this->technicians(), 'can' => $this->can($request),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $v = $request->validate([
            'subject' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:20000'],
            'type' => ['required', Rule::in(array_keys(Ticket::TYPES))], 'priority' => ['required', Rule::in(array_keys(Ticket::PRIORITIES))],
            'category' => ['nullable', 'string', 'max:120'], 'requester' => ['nullable', 'string', 'max:255'],
            'device_id' => ['nullable', 'uuid'], 'asset_id' => ['nullable', 'uuid'], 'team' => ['nullable', 'string', 'max:120'],
        ]);
        $requester = $this->resolveRequester((string) ($v['requester'] ?? ''));
        if (trim((string) ($v['requester'] ?? '')) !== '' && $requester['requester_directory_user_id'] === null && $requester['requester_email'] === null) {
            throw ValidationException::withMessages(['requester' => 'Choose a person from the directory or type an e-mail address.']);
        }
        $assignee = null;
        if ($request->filled('assignee_user_id')) {
            $assignee = (int) $request->input('assignee_user_id');
            abort_unless($assignee === (int) $request->user()->id || $request->user()->hasPermission('helpdesk.manage'), 403);
        }
        $ticket = $this->tickets->create(array_merge($v, $requester, ['assignee_user_id' => $assignee]), $request->user());

        return redirect()->route('admin.helpdesk.show', ['ticketId' => $ticket->id])->with('status', $ticket->reference().' was created.');
    }

    public function show(Request $request, string $ticketId): View
    {
        $ticket = Ticket::query()->findOrFail($ticketId);
        $device = $ticket->device_id ? Device::query()->find($ticket->device_id) : null;

        return view('admin.helpdesk.show', [
            'ticket' => $ticket,
            'comments' => $ticket->comments()->get(),
            'events' => $ticket->events()->limit(200)->get(),
            'attachments' => $ticket->attachments()->get(),
            'linkedArticles' => $ticket->articles()->get(),
            'articles' => KbArticle::query()->where('status', 'published')->orderBy('title')->limit(300)->get(['id', 'title']),
            'assignee' => $ticket->assignee_user_id ? User::query()->find($ticket->assignee_user_id) : null,
            'technicians' => $this->technicians(),
            'device' => $device,
            'asset' => $ticket->asset_id ? Asset::query()->find($ticket->asset_id) : null,
            'devices' => Device::query()->orderBy('hostname')->limit(500)->get(['id', 'hostname']),
            'assets' => Asset::query()->orderBy('asset_tag')->limit(500)->get(['id', 'asset_tag', 'name']),
            'health' => $device ? $this->deviceHealth($device) : null,
            'actions' => $device ? $this->deviceActions($device, $request) : [],
            'approval' => $ticket->approval_request_id ? ApprovalRequest::query()->find($ticket->approval_request_id) : null,
            'transitions' => TicketService::FLOW[$ticket->status] ?? [],
            'can' => $this->can($request),
        ]);
    }

    public function transition(Request $request, string $ticketId): RedirectResponse
    {
        $ticket = Ticket::query()->findOrFail($ticketId);
        $v = $request->validate(['status' => ['required', Rule::in(array_keys(Ticket::STATUSES))], 'note' => ['nullable', 'string', 'max:500']]);

        return $this->attempt(fn () => $this->tickets->transition($ticket, $v['status'], $request->user(), $v['note'] ?? null), 'Status updated.');
    }

    public function comment(Request $request, string $ticketId): RedirectResponse
    {
        $ticket = Ticket::query()->findOrFail($ticketId);
        $v = $request->validate(['body' => ['required', 'string', 'max:20000'], 'visibility' => ['required', 'in:public,internal']]);
        $this->tickets->comment($ticket, $v['body'], $v['visibility'], $request->user());

        return back()->with('status', 'Comment added.');
    }

    public function publishDraft(Request $request, string $ticketId, string $commentId): RedirectResponse
    {
        $ticket = Ticket::query()->findOrFail($ticketId);
        $draft = TicketComment::query()->where('ticket_id', $ticket->id)->findOrFail($commentId);

        return $this->attempt(fn () => $this->tickets->publishDraft($ticket, $draft, $request->user()), 'Draft published.');
    }

    public function update(Request $request, string $ticketId): RedirectResponse
    {
        $ticket = Ticket::query()->findOrFail($ticketId);
        $v = $request->validate([
            'priority' => ['nullable', Rule::in(array_keys(Ticket::PRIORITIES))], 'assignee_user_id' => ['nullable', 'integer'],
            'team' => ['nullable', 'string', 'max:120'], 'device_id' => ['nullable', 'uuid'], 'asset_id' => ['nullable', 'uuid'],
        ]);
        if ($request->has('assignee_user_id') || $request->has('team')) {
            $assignee = $request->filled('assignee_user_id') ? (int) $request->input('assignee_user_id') : null;
            // Taking a ticket yourself is "work"; handing it to someone else or to nobody is "manage".
            abort_unless($request->user()->hasPermission('helpdesk.manage') || ($assignee === (int) $request->user()->id && $request->input('team', $ticket->team) === $ticket->team), 403);
            $this->tickets->assign($ticket, $assignee, $request->input('team', $ticket->team), $request->user());
        }
        if (! empty($v['priority'])) {
            $this->tickets->setPriority($ticket->refresh(), $v['priority'], $request->user());
        }
        if ($request->has('device_id') || $request->has('asset_id')) {
            $this->tickets->linkDevice($ticket->refresh(), $v['device_id'] ?? null, $v['asset_id'] ?? null, $request->user());
        }

        return back()->with('status', 'Saved.');
    }

    public function linkArticle(Request $request, string $ticketId): RedirectResponse
    {
        $ticket = Ticket::query()->findOrFail($ticketId);
        $article = KbArticle::query()->where('status', 'published')->findOrFail((string) $request->validate(['article_id' => ['required', 'uuid']])['article_id']);
        $this->tickets->linkArticle($ticket, $article, $request->user());

        return back()->with('status', 'Article linked.');
    }

    public function unlinkArticle(Request $request, string $ticketId, string $articleId): RedirectResponse
    {
        $ticket = Ticket::query()->findOrFail($ticketId);
        $this->tickets->unlinkArticle($ticket, KbArticle::query()->findOrFail($articleId), $request->user());

        return back()->with('status', 'Article unlinked.');
    }

    public function attach(Request $request, string $ticketId): RedirectResponse
    {
        $ticket = Ticket::query()->findOrFail($ticketId);
        $request->validate(['file' => ['required', 'file', 'max:5120']]);
        $this->tickets->attach($ticket, $request->file('file'), $request->user());

        return back()->with('status', 'Attachment added.');
    }

    public function download(Request $request, string $ticketId, string $attachmentId): BinaryFileResponse
    {
        $attachment = TicketAttachment::query()->where('ticket_id', $ticketId)->findOrFail($attachmentId);
        Ticket::query()->findOrFail($ticketId); // tenant scope applies
        $path = app(SecureUploadStore::class)->resolvePrivate('ticket-attachments', $attachment->stored_name);
        abort_if($path === null, 404);

        return response()->download($path, $attachment->original_name, [
            'Content-Type' => $attachment->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function decide(Request $request, string $ticketId): RedirectResponse
    {
        $ticket = Ticket::query()->findOrFail($ticketId);
        $v = $request->validate(['decision' => ['required', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:500'], 'confirm_password' => ['nullable', 'string', 'max:255']]);
        if ($v['decision'] === 'approve') {
            // Approving asks for the approver's own password (the requester may approve their own change); rejecting needs none.
            $request->validate(ActionConfirmation::rule());
            app(ActionConfirmation::class)->require($request->user(), $request->input('confirm_password'), 'helpdesk.change.approve', 'ticket', (string) $ticket->id);
        }

        return $this->attempt(fn () => $this->tickets->decideChange($ticket, $v['decision'] === 'approve', $request->user(), $v['note'] ?? null), 'Decision recorded.');
    }

    private function attempt(callable $fn, string $ok): RedirectResponse
    {
        try {
            $fn();
        } catch (TicketException $e) {
            return back()->withErrors(['ticket' => $e->getMessage()]);
        }

        return back()->with('status', $ok);
    }

    /** @return array<string,bool> */
    private function can(Request $request): array
    {
        $u = $request->user();

        return ['work' => (bool) $u?->hasPermission('helpdesk.work'), 'manage' => (bool) $u?->hasPermission('helpdesk.manage'), 'kb' => (bool) $u?->hasPermission('kb.manage')];
    }

    /** @return array{requester_directory_user_id:?string,requester_name:?string,requester_email:?string} */
    private function resolveRequester(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return ['requester_directory_user_id' => null, 'requester_name' => null, 'requester_email' => null];
        }
        $lower = mb_strtolower($text);
        $person = DirectoryUser::query()->where(fn ($q) => $q->whereRaw('lower(username) = ?', [$lower])->orWhereRaw('lower(email) = ?', [$lower])->orWhereRaw('lower(display_name) = ?', [$lower]))->first();
        if ($person) {
            return ['requester_directory_user_id' => $person->id, 'requester_name' => $person->display_name ?: $person->username, 'requester_email' => $person->email];
        }

        return filter_var($text, FILTER_VALIDATE_EMAIL)
            ? ['requester_directory_user_id' => null, 'requester_name' => null, 'requester_email' => $text]
            : ['requester_directory_user_id' => null, 'requester_name' => $text, 'requester_email' => null];
    }

    /** @return array<int,string> */
    private function people(): array
    {
        return DirectoryUser::query()->where('state', 'active')->orderBy('display_name')->limit(500)->get(['display_name', 'username'])->map(fn ($p) => $p->display_name ?: $p->username)->unique()->values()->all();
    }

    private function technicians()
    {
        $slugs = ['helpdesk.work', 'helpdesk.manage'];

        // hasPermission() reads is_active and tenant_id: loading only id and name made every user fail it, so nobody could be assigned.
        return User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'is_active', 'tenant_id'])
            ->filter(fn (User $u) => collect($slugs)->contains(fn ($s) => $u->hasPermission($s)))->values();
    }

    /** @return array<string,mixed>|null */
    private function deviceHealth(Device $device): ?array
    {
        $health = null;
        try {
            $score = DeviceHealthScore::query()->where('device_id', $device->id)->latest('scored_at')->first();
            $health = $score ? ['score' => $score->score, 'band' => $score->band, 'at' => $score->scored_at] : null;
        } catch (\Throwable) {
            $health = null;
        }
        $protection = DeviceProtectionState::query()->where('device_id', $device->id)->first();

        return [
            'status' => $device->presence(), 'last_seen' => $device->last_seen_at, 'os' => trim($device->os_name.' '.$device->os_version),
            'agent' => $device->agent_version, 'protection' => $protection?->effective_state, 'health' => $health,
        ];
    }

    /** Links to features that already exist; a link is only offered when the route exists and the person may use it. @return array<int,array{label:string,url:string,note:string}> */
    private function deviceActions(Device $device, Request $request): array
    {
        $u = $request->user();
        $links = [];
        $add = function (string $route, string $permission, string $label, string $note) use (&$links, $device, $u): void {
            if (Route::has($route) && $u->hasPermission($permission)) {
                $links[] = ['label' => $label, 'url' => route($route, ['deviceId' => $device->id]), 'note' => $note];
            }
        };
        $add('admin.devices.show', 'devices.read', 'Open device page', 'Jobs, packages, reboot and logs actions live here.');
        $add('admin.protection.devices.show', 'protection.view', 'Workstation Protection', 'Protection state, restart and recovery actions.');
        $add('admin.patch.devices.show', 'patch.view', 'Updates for this PC', 'Pending updates and scan.');
        $add('admin.intelligence.telemetry.device', 'health.read', 'Diagnostics and telemetry', 'Detailed telemetry and recent logs.');
        $add('admin.intelligence.health.device', 'health.read', 'Health detail', 'Health score breakdown.');

        return $links;
    }
}
