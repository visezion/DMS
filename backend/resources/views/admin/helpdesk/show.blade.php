@php
    $now = now();
    // A due time as markup: the date and "in 3 hours" come from Carbon in the page language, the words around them are translated.
    $slaLine = function ($due, $breached, $doneAt) use ($now): \Illuminate\Support\HtmlString {
        if ($due === null) { return new \Illuminate\Support\HtmlString('<span>No target</span>'); }
        $html = '<span translate="no">'.e($due->isoFormat('lll')).'</span>';
        if ($breached) { return new \Illuminate\Support\HtmlString($html.' (<span>breached</span>)'); }
        if ($doneAt === null && $due->gt($now)) { $html .= ' (<span translate="no">'.e($due->diffForHumans()).'</span>)'; }

        return new \Illuminate\Support\HtmlString($html);
    };
    $when = fn ($t) => $t->isoFormat('lll');
    $priorityTone = ['critical' => 'danger', 'high' => 'warning', 'medium' => 'info', 'low' => 'neutral'];
@endphp
<x-helpdesk.page :title="$ticket->reference().' '.$ticket->subject" :title-is-data="true" :description="(\App\Models\Helpdesk\Ticket::TYPES[$ticket->type] ?? $ticket->type).' · '.\App\Models\Helpdesk\Ticket::sourceLabel($ticket->source)" help="Update the status, reply and link the device or asset from this page.">
    {{-- Modern view only: the ticket as a conversation thread (partials/modern-desk/helpdesk-ticket); it hides the classic summary box. --}}
    @include('partials.modern-desk.helpdesk-ticket')
    <section class="grid gap-4 lg:grid-cols-3" data-ticket-layout>
        <div class="space-y-4 lg:col-span-2" data-ticket-main>
            <x-ui.hero :tone="($ticket->response_breached || $ticket->resolve_breached) ? 'danger' : ($ticket->isActive() ? 'accent' : 'success')" data-ticket-summary>
                <div class="flex flex-wrap gap-2">
                    <x-ui.badge :tone="$priorityTone[$ticket->priority] ?? 'neutral'"><span>{{ \App\Models\Helpdesk\Ticket::PRIORITIES[$ticket->priority] ?? $ticket->priority }} priority</span></x-ui.badge>
                    <x-ui.badge tone="info" data-ticket-status>{{ \App\Models\Helpdesk\Ticket::statusLabel($ticket->status) }}</x-ui.badge>
                    @if ($ticket->response_breached)<x-ui.badge tone="danger">Response SLA breached</x-ui.badge>@endif
                    @if ($ticket->resolve_breached)<x-ui.badge tone="danger">Resolution SLA breached</x-ui.badge>@endif
                    @if ($ticket->occurrences > 1)<x-ui.badge tone="warning">Happened {{ $ticket->occurrences }} times</x-ui.badge>@endif
                </div>
                @if ($ticket->description)<p class="mt-3 whitespace-pre-line text-sm text-slate-800" translate="no">{{ $ticket->description }}</p>@endif
                <dl class="mt-3 grid gap-2 text-sm md:grid-cols-2 [&>div]:min-w-0 [&_dd]:break-words [&_dd]:[overflow-wrap:anywhere]">
                    <div><dt class="text-xs text-slate-500">Requester</dt><dd>@if ($ticket->requester_name)<span translate="no">{{ $ticket->requester_name }}</span>@endif @if ($ticket->requester_email)@if ($ticket->requester_name)&lt;@endif<span translate="no">{{ $ticket->requester_email }}</span>@if ($ticket->requester_name)&gt;@endif @endif @if (! $ticket->requester_name && ! $ticket->requester_email)<span>Unknown</span>@endif @if ($ticket->requester_directory_user_id)<x-ui.badge tone="success" label="Directory" />@endif</dd></div>
                    <div><dt class="text-xs text-slate-500">Assigned</dt><dd>@if ($assignee)<span translate="no">{{ $assignee->name }}</span>@else<span>Nobody</span>@endif @if ($ticket->team)(<span translate="no">{{ $ticket->team }}</span>)@endif</dd></div>
                    <div><dt class="text-xs text-slate-500">First response due</dt><dd>{{ $slaLine($ticket->response_due_at, $ticket->response_breached, $ticket->first_response_at) }}</dd></div>
                    <div><dt class="text-xs text-slate-500">Resolution due</dt><dd>{{ $slaLine($ticket->resolve_due_at, $ticket->resolve_breached, $ticket->resolved_at) }}</dd></div>
                </dl>
            </x-ui.hero>

            @if ($approval)
                <x-ui.alert tone="warning" data-change-approval>
                    <p class="font-semibold"><span>Change approval</span>: <span>{{ \App\Support\EnumLabel::words(ucfirst((string) $approval->status)) }}</span></p>
                    @if ($approval->status === 'pending' && $can['manage'])
                        <form method="post" action="{{ route('admin.helpdesk.approval', ['ticketId' => $ticket->id]) }}" class="mt-2 flex flex-wrap gap-2">@csrf
                            <input class="pr-field" name="note" maxlength="500" placeholder="Note (optional)">
                            <x-ui.confirm-password />
                            <button class="pr-btn pr-btn-sm" name="decision" value="approve" type="submit">Approve</button>
                            <button class="pr-btn pr-btn-secondary pr-btn-sm" name="decision" value="reject" type="submit" formnovalidate>Reject</button>
                        </form>
                    @elseif ($approval->status === 'pending')
                        <p class="mt-1">Waiting for a person who manages the helpdesk, who confirms with their password.</p>
                    @endif
                </x-ui.alert>
            @endif

            <x-ui.card title="Conversation" icon="scroll-text" data-ticket-comments>
                <ul class="mt-3 space-y-3">
                    @foreach ($comments as $c)
                        <li style="--n: {{ $loop->index }}" class="rounded-xl border p-3 text-sm {{ $c->visibility === 'internal' ? 'border-amber-200 bg-amber-50 text-amber-950' : 'border-slate-200 bg-slate-50 text-slate-800' }}" data-comment data-visibility="{{ $c->visibility }}">
                            <p class="text-xs"><strong @if (! $c->ai_draft && $c->author_label) translate="no" @endif>{{ $c->author_label ?? 'Someone' }}</strong> - <span>{{ $c->visibility === 'internal' ? 'internal note' : 'public reply' }}</span> - <span translate="no">{{ $when($c->created_at) }}</span>@if ($c->ai_draft) - <strong>AI draft, not sent</strong>@endif</p>
                            <p class="mt-1 whitespace-pre-line" @if (! $c->ai_draft) translate="no" @endif>{{ $c->body }}</p>
                            @if ($c->ai_draft && $can['work'])
                                <form method="post" action="{{ route('admin.helpdesk.comment.publish', ['ticketId' => $ticket->id, 'commentId' => $c->id]) }}" class="mt-2">@csrf<button class="pr-btn pr-btn-sm" type="submit">I reviewed it: publish as my reply</button></form>
                            @endif
                        </li>
                    @endforeach
                    @if ($comments->isEmpty())<li class="text-sm text-slate-500">No comments yet.</li>@endif
                </ul>
                @if ($can['work'])
                    <form method="post" action="{{ route('admin.helpdesk.comment', ['ticketId' => $ticket->id]) }}" class="mt-3 space-y-2" data-comment-form>@csrf
                        <textarea class="pr-field w-full" name="body" rows="3" required maxlength="20000" placeholder="{{ app(\App\Support\UiTextLocalizer::class)->translatePlain('Write a comment', app()->getLocale())['text'] }}"></textarea>
                        <div class="flex flex-wrap items-center gap-2">
                            <select name="visibility" class="pr-field"><option value="internal">Internal note (team only)</option><option value="public">Public reply (the requester may see it)</option></select>
                            <button class="pr-btn" type="submit">Add comment</button>
                        </div>
                    </form>
                @endif
            </x-ui.card>

            <x-ui.card title="History" icon="history" data-ticket-history>
                <ol class="ds-timeline text-sm">@foreach ($events as $e)<x-ui.timeline-item :tone="str_contains((string) $e->type, 'breach') ? 'danger' : (str_contains((string) $e->type, 'resolv') || str_contains((string) $e->type, 'clos') ? 'success' : 'neutral')" data-ticket-event data-event-type="{{ $e->type }}">@php $localSummary = \App\Services\Helpdesk\EventText::localize((string) $e->summary); @endphp@if ($localSummary !== null)<span translate="no">{{ $localSummary }}</span>@else<span>{{ \App\Services\Helpdesk\EventText::readable((string) $e->summary) }}</span>@endif <span class="text-xs text-slate-500"><span translate="no">{{ $when($e->created_at) }}</span>@if ($e->actor_label) · <span translate="no">{{ $e->actor_label }}</span>@endif</span></x-ui.timeline-item>@endforeach</ol>
            </x-ui.card>
        </div>

        <div class="space-y-4" data-ticket-side>
            @if ($can['work'])
                <x-ui.card title="Workflow" icon="list-checks" data-ticket-workflow>
                    @if ($transitions !== [])
                        <form method="post" action="{{ route('admin.helpdesk.status', ['ticketId' => $ticket->id]) }}" class="mt-2 space-y-2">@csrf
                            <select name="status" class="pr-field w-full">@foreach ($transitions as $s)<option value="{{ $s }}">Move to {{ \App\Models\Helpdesk\Ticket::STATUSES[$s] }}</option>@endforeach</select>
                            <input class="pr-field w-full" name="note" maxlength="500" placeholder="Note (optional)">
                            <button class="pr-btn pr-btn-sm" type="submit">Change status</button>
                        </form>
                    @endif
                    <form method="post" action="{{ route('admin.helpdesk.update', ['ticketId' => $ticket->id]) }}" class="mt-3 space-y-2">@csrf
                        <label class="text-xs text-slate-600">Priority<select name="priority" class="pr-field w-full">@foreach (\App\Models\Helpdesk\Ticket::PRIORITIES as $k => $l)<option value="{{ $k }}" @selected($ticket->priority === $k)>{{ $l }}</option>@endforeach</select></label>
                        <label class="text-xs text-slate-600">Technician<select name="assignee_user_id" class="pr-field w-full"><option value="">Nobody</option>@foreach ($technicians as $u)@if ($can['manage'] || $u->id === auth()->id())<option value="{{ $u->id }}" @selected($ticket->assignee_user_id === $u->id) translate="no">{{ $u->name }}</option>@endif @endforeach</select></label>
                        <label class="text-xs text-slate-600">Team<input class="pr-field w-full" name="team" value="{{ $ticket->team }}" maxlength="120" @disabled(! $can['manage'])></label>
                        <button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Save</button>
                    </form>
                </x-ui.card>
            @endif

            <x-ui.card title="Device and asset" icon="monitor" data-ticket-device>
                @if ($asset)<p class="mt-1 text-sm"><a class="underline" href="{{ route('admin.assets.register.show', ['assetId' => $asset->id]) }}">{{ $asset->asset_tag }}</a> <span translate="no">{{ $asset->name }}</span>@if ($asset->assigned_label) (<span>assigned to</span> <span translate="no">{{ $asset->assigned_label }}</span>)@endif</p>@endif
                @if ($device && $health)
                    <ul class="mt-2 space-y-1 text-sm">
                        <li><span translate="no">{{ $device->hostname }}</span>: <span>{{ $health['status'] }}</span>, <span>last seen</span> @if ($health['last_seen'])<span translate="no">{{ $health['last_seen']->diffForHumans() }}</span>@else<span>never</span>@endif</li>
                        <li><span translate="no">{{ $health['os'] }}</span>, <span>Agent</span> @if ($health['agent'])<span translate="no">{{ $health['agent'] }}</span>@else<span>unknown</span>@endif</li>
                        <li><span>Protection</span>: <span>{{ $health['protection'] ? \App\Support\EnumLabel::words($health['protection']) : 'not installed' }}</span></li>
                        <li><span>Health score</span>: @if ($health['health'])<span translate="no">{{ $health['health']['score'] }}</span> (<span>{{ $health['health']['band'] }}</span>)@else<span>no score yet</span>@endif</li>
                    </ul>
                    @if ($actions !== [])
                        <p class="mt-2 text-xs font-semibold text-slate-600">Go to</p>
                        <ul class="mt-1 space-y-1 text-sm">@foreach ($actions as $a)<li><a class="underline" href="{{ $a['url'] }}">{{ $a['label'] }}</a> <span class="text-xs text-slate-500">{{ $a['note'] }}</span></li>@endforeach</ul>
                    @endif
                @elseif (! $asset)
                    <p class="mt-1 text-sm text-slate-500">Not linked to a device or asset.</p>
                @endif
                @if ($can['work'])
                    <form method="post" action="{{ route('admin.helpdesk.update', ['ticketId' => $ticket->id]) }}" class="mt-3 space-y-2">@csrf
                        <label class="block text-xs text-slate-600">Device
                            <select name="device_id" class="pr-field w-full"><option value="">No device</option>
                                @if ($device && ! $devices->contains('id', $device->id))<option value="{{ $device->id }}" selected translate="no">{{ $device->hostname }}</option>@endif
                                @foreach ($devices as $d)<option value="{{ $d->id }}" @selected((string) $ticket->device_id === (string) $d->id) translate="no">{{ $d->hostname }}</option>@endforeach
                            </select>
                        </label>
                        <label class="block text-xs text-slate-600">Asset
                            <select name="asset_id" class="pr-field w-full"><option value="">No asset</option>
                                @if ($asset && ! $assets->contains('id', $asset->id))<option value="{{ $asset->id }}" selected translate="no">{{ $asset->asset_tag }} - {{ $asset->name }}</option>@endif
                                @foreach ($assets as $a)<option value="{{ $a->id }}" @selected((string) $ticket->asset_id === (string) $a->id) translate="no">{{ $a->asset_tag }} - {{ $a->name }}</option>@endforeach
                            </select>
                        </label>
                        <button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Update link</button>
                    </form>
                @endif
            </x-ui.card>

            <x-ui.card title="Knowledge base" icon="book-open" data-ticket-kb>
                <ul class="mt-1 space-y-1 text-sm">
                    @forelse ($linkedArticles as $a)
                        <li><a class="underline" href="{{ route('admin.helpdesk.kb.show', ['slug' => $a->slug]) }}"><span translate="no">{{ $a->title }}</span></a>
                            @if ($can['work'])<form method="post" class="inline" action="{{ route('admin.helpdesk.article.unlink', ['ticketId' => $ticket->id, 'articleId' => $a->id]) }}">@csrf<button class="text-xs text-slate-500 underline" type="submit">Remove</button></form>@endif</li>
                    @empty<li class="text-slate-500">No articles linked.</li>@endforelse
                </ul>
                @if ($can['work'] && $articles->isNotEmpty())
                    <form method="post" action="{{ route('admin.helpdesk.article.link', ['ticketId' => $ticket->id]) }}" class="mt-2 flex gap-2">@csrf
                        <select name="article_id" class="pr-field flex-1">@foreach ($articles as $a)<option value="{{ $a->id }}" translate="no">{{ $a->title }}</option>@endforeach</select>
                        <button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Link</button>
                    </form>
                @endif
            </x-ui.card>

            <x-ui.card title="Attachments" icon="file-text" data-ticket-attachments>
                <ul class="mt-1 space-y-1 text-sm">@forelse ($attachments as $a)<li><a class="underline" href="{{ route('admin.helpdesk.attachment', ['ticketId' => $ticket->id, 'attachmentId' => $a->id]) }}"><span translate="no">{{ $a->original_name }}</span></a> <span class="text-xs text-slate-500">{{ $a->size_bytes < 1024 ? $a->size_bytes.' B' : ($a->size_bytes < 1048576 ? round($a->size_bytes / 1024, 1).' KB' : round($a->size_bytes / 1048576, 1).' MB') }}</span></li>@empty<li class="text-slate-500">None.</li>@endforelse</ul>
                @if ($can['work'])
                    <form method="post" action="{{ route('admin.helpdesk.attach', ['ticketId' => $ticket->id]) }}" enctype="multipart/form-data" class="mt-2 space-y-2">@csrf
                        <input class="pr-field w-full" type="file" name="file" required accept=".png,.jpg,.jpeg,.gif,.webp,.pdf,.txt">
                        <p class="text-xs text-slate-500">PNG, JPEG, GIF, WebP, PDF or plain text, up to 5 MB.</p>
                        <button class="pr-btn pr-btn-secondary pr-btn-sm" type="submit">Upload</button>
                    </form>
                @endif
            </x-ui.card>
        </div>
    </section>
</x-helpdesk.page>
