{{-- Privileged execution panel of one policy version: what it runs, approval state and the real actions (request, approve, reject, cancel). --}}
@php
    $status = (string) ($priv['status'] ?? 'not_required');
    $approval = $priv['approval'] ?? null;
@endphp
@if(($priv['class'] ?? 'standard') === 'vetted')
    <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-xs text-emerald-900">
        <p class="font-semibold">Vetted preset</p>
        <p class="mt-1">Every command in this version is exactly the text shipped with DMS. It needs no confirmation. Any edit to a command makes it privileged.</p>
    </div>
@elseif(!empty($priv['privileged']))
    <div class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-xs text-amber-950 space-y-2" id="privileged-{{ $version->id }}">
        <div class="flex flex-wrap items-center gap-2">
            <span class="rounded-full border border-amber-400 bg-amber-100 px-2 py-0.5 font-semibold">Privileged (runs as SYSTEM)</span>
            <span class="rounded-full border border-slate-300 bg-white px-2 py-0.5"><span>Approval:</span> <span>{{ \App\Services\Policies\PrivilegedExecutionService::statusLabel($status) }}</span></span>
        </div>
        <p>This version can run a free-form command as SYSTEM on devices. It is sent to devices only after an administrator with the privileged execution permission confirms exactly this content with their own password. Any edit cancels the confirmation.</p>
        @if(!empty($priv['message']))
            <p class="rounded border border-rose-200 bg-rose-50 p-2 text-rose-900"><span class="font-semibold">Dispatch blocked:</span> <span>{{ $priv['message'] }}</span></p>
        @endif
        @if(!empty($priv['commands']))
            <div>
                <p class="font-semibold">Commands it can run (secrets are masked)</p>
                <ul class="mt-1 space-y-1">
                    @foreach($priv['commands'] as $command)
                        <li class="font-mono text-[11px] break-all"><span class="text-slate-500">{{ $command['type'] }}:</span> <span>{{ $command['command'] }}</span> @if($command['vetted'])<span class="text-emerald-700">(shipped text)</span>@endif</li>
                    @endforeach
                </ul>
            </div>
        @endif
        <p class="text-[11px] text-slate-600"><span>Content fingerprint:</span> <span class="font-mono">{{ substr((string) ($priv['content_sha256'] ?? ''), 0, 16) }}</span> <span>Author:</span> <span>{{ $priv['author'] ?? '-' }}</span></p>
        @if($approval)
            <p class="text-[11px] text-slate-700">
                <span>Requested by</span> <span>{{ $approval['requested_by'] ?? '-' }}</span>@if(!empty($approval['reason'])) <span>{{ $approval['reason'] }}</span>@endif
                @if($approval['decided_by'] ?? null) <span>Decided by</span> <span>{{ $approval['decided_by'] }}</span> @if(!empty($approval['decision_note']))<span>{{ $approval['decision_note'] }}</span>@endif @endif
                @if(!empty($approval['grandfathered'])) <span>Approved automatically at upgrade because it was already in use; any edit needs a real approval.</span> @endif
                @if(!empty($approval['expires_at']) && empty($approval['dispatched']) && $status !== 'expired') <span>Valid until</span> <span>{{ \Illuminate\Support\Carbon::parse($approval['expires_at'])->format('Y-m-d H:i') }}</span> <span>(until its first dispatch).</span> @endif
            </p>
        @endif

        @if(in_array($status, ['needs_request', 'rejected', 'expired', 'invalidated', 'revoked'], true) && !empty($canPrivileged))
            <form method="POST" action="{{ route('admin.policies.versions.privileged.request', [$policy->id, $version->id]) }}" class="flex flex-wrap items-end gap-2">
                @csrf
                <input name="reason" required minlength="5" maxlength="1000" placeholder="Why must this run as SYSTEM?" class="rounded border border-slate-300 px-2 py-1 flex-1 min-w-48"/>
                <x-ui.confirm-password />
                <button class="rounded bg-skyline text-white px-3 py-1">Confirm and allow</button>
            </form>
        @elseif($status === 'pending' && !empty($canPrivileged))
            <div class="grid gap-2 md:grid-cols-2">
                <form method="POST" action="{{ route('admin.policies.versions.privileged.approve', [$policy->id, $version->id]) }}" class="flex flex-wrap items-end gap-2">
                    @csrf
                    <input name="reason" required minlength="5" maxlength="1000" placeholder="Reason for confirming" class="rounded border border-slate-300 px-2 py-1 flex-1 min-w-40"/>
                    <x-ui.confirm-password />
                    <button class="rounded bg-emerald-600 text-white px-3 py-1">Confirm and allow</button>
                </form>
                <form method="POST" action="{{ route('admin.policies.versions.privileged.reject', [$policy->id, $version->id]) }}" class="flex flex-wrap items-center gap-2">
                    @csrf
                    <input name="reason" required minlength="5" maxlength="1000" placeholder="Reason for rejecting" class="rounded border border-slate-300 px-2 py-1 flex-1 min-w-40"/>
                    <button class="rounded bg-rose-600 text-white px-3 py-1">Reject</button>
                </form>
            </div>
        @elseif($status === 'pending')
            <p class="text-[11px] text-slate-600">Only people with the privileged execution permission can confirm or reject.</p>
        @endif

        @if(!empty($canPrivileged))
            <form method="POST" action="{{ route('admin.policies.versions.privileged.cancel', [$policy->id, $version->id]) }}" class="flex flex-wrap items-center gap-2 border-t border-amber-200 pt-2" onsubmit="return confirm('Cancel every queued or undelivered apply job of this version and revoke its approval?')">
                @csrf
                <input name="reason" required minlength="5" maxlength="1000" placeholder="Reason for emergency cancel" class="rounded border border-slate-300 px-2 py-1 flex-1 min-w-48"/>
                <button class="rounded bg-rose-700 text-white px-3 py-1">Cancel queued jobs and revoke approval</button>
            </form>
        @endif
        <p class="text-[11px] text-slate-600">Approval is valid for {{ $days ?? 7 }} days until the version is first sent; assigning it to more than {{ $maxDevices ?? 25 }} devices needs the wide scope confirmation.</p>
    </div>
@endif
