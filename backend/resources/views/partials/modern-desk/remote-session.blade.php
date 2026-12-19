{{--
    Modern view, Remote support > one session: the call screen. A large computer glyph (a ring pulses while the session is open), the state and reason,
    and a five-step timeline: requested, approved, the person at the PC, opened, ended. The details and the action buttons (approve with password, decline,
    open session, cancel, end) are the classic cards below, unchanged. Included by admin/remote/session.blade.php; reads $session, $device, $requester,
    $approver, $label, $consent. Modern view only (.mu-only).
--}}
@php
    $rmSt = $session->status;
    $rmApproved = $session->approved_at !== null;
    $rmStepA = $rmApproved ? 'done' : ($rmSt === 'awaiting_approval' ? 'current' : ($rmSt === 'declined' ? 'bad' : 'skip'));
    $rmCons = $session->consent_result;
    $rmStepC = in_array($rmCons, ['granted', 'notified', 'not_required'], true) ? 'done' : ($rmCons === 'pending' ? ($rmSt === 'awaiting_approval' ? 'todo' : 'current') : (in_array($rmCons, ['denied', 'timeout', 'no_user', 'failed'], true) ? 'bad' : 'todo'));
    $rmStepO = $session->started_at ? 'done' : ($rmSt === 'ready' ? 'current' : (in_array($rmSt, ['declined', 'failed', 'cancelled', 'expired'], true) ? 'bad' : 'todo'));
    $rmStepE = $session->ended_at ? 'done' : ($rmSt === 'active' ? 'current' : 'todo');
    $rmSteps = [
        ['Requested', 'done', $session->created_at?->format('Y-m-d H:i'), false],
        ['Approved', $rmStepA, $rmApproved ? ($approver?->name ?? '').' '.$session->approved_at?->format('H:i') : ($rmStepA === 'skip' ? 'Not required by the rule' : ''), ! $rmApproved],
        ['Person at the PC', $rmStepC, $consent[$rmCons] ?? $rmCons, isset($consent[$rmCons])],
        ['Opened', $rmStepO, $session->started_at?->format('H:i') ?? '', false],
        ['Ended', $rmStepE, $session->ended_at?->format('H:i') ?? '', false],
    ];
@endphp
<section class="mu-only rm-root" data-mu-desk="remote-session" aria-label="Remote session" data-state="{{ $session->status }}">
    <div class="rm-screen rm-glass">
        <span class="rm-glyph" data-s="{{ $rmSt === 'active' ? 'active' : (in_array($rmSt, ['awaiting_approval', 'awaiting_consent', 'ready'], true) ? 'wait' : (in_array($rmSt, ['declined', 'failed'], true) ? 'bad' : '')) }}"><x-icon name="monitor-up" :size="34" /></span>
        <h2 @if ($device) translate="no" @endif>{{ $device?->hostname ?? 'Removed computer' }}</h2>
        <span class="rm-chip" data-tone="{{ in_array($rmSt, ['active', 'ended'], true) ? 'ok' : (in_array($rmSt, ['declined', 'failed'], true) ? 'bad' : (in_array($rmSt, ['awaiting_approval', 'awaiting_consent', 'ready'], true) ? 'warn' : '')) }}"><i></i><span>{{ $label[$rmSt] ?? $rmSt }}</span></span>
        <p><span translate="no">{{ ucfirst($session->provider) }}, {{ $session->method }}</span>@if ($requester) &middot; <span translate="no">{{ $requester->name }}</span>@endif</p>
        @if ($session->reason)<p>{{ $session->reason }}</p>@endif
        <ol class="rm-steps" data-rm-steps>
            @foreach ($rmSteps as $i => [$t, $st, $note, $noteText])
                <li data-s="{{ $st }}" style="--i: {{ $i }}"><b>@if ($st === 'done')<x-icon name="check" :size="14" />@elseif ($st === 'bad')<x-icon name="x" :size="14" />@else{{ $i + 1 }}@endif</b><strong>{{ $t }}</strong><span @unless ($noteText) translate="no" @endunless>{{ $note }}</span></li>
            @endforeach
        </ol>
    </div>
</section>
