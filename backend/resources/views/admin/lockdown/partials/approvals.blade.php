{{-- Inputs: $approvals (pending LockdownApproval collection), $can (array), $userId --}}
@if ($approvals->isNotEmpty())
    <x-ui.card title="Waiting for approval" description="Older requests that were never decided. Confirm with your password to approve one. Nothing is blocked before then." icon="clock" data-lockdown-approvals style="border-color: var(--ds-warning-bd)">
        <ul class="space-y-3">
            @foreach ($approvals as $approval)
                <li class="rounded-xl border p-3" style="border-color: var(--ds-border)" data-approval="{{ $approval->display_id }}">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="pr-mono text-xs font-semibold">{{ $approval->display_id }}</span>
                        <x-lockdown.badge tone="{{ $approval->kind === 'enforce' ? 'rose' : 'amber' }}" :icon="$approval->kind === 'enforce' ? 'shield-check' : 'key-round'">{{ $approval->kind === 'enforce' ? 'Switch to enforce' : 'Allow another app while enforcing' }}</x-lockdown.badge>
                    </div>
                    <p class="mt-1 text-xs" style="color: var(--ds-muted)">Asked by {{ $approval->requested_by_label ?? 'someone' }} {{ $approval->created_at?->diffForHumans() }}. {{ $approval->reason }}</p>
                    @if ($can['enforce'] ?? false)
                        <div class="mt-3 flex flex-wrap items-end gap-2">
                            <form method="post" action="{{ route('admin.lockdown.approvals.approve', ['approvalId' => $approval->id]) }}" class="flex flex-wrap items-end gap-2">@csrf
                                <x-ui.confirm-password />
                                <button type="submit" class="ds-btn ds-btn--primary ds-btn--sm" data-approve><x-icon name="check" :size="16" /><span>Approve and publish</span></button>
                            </form>
                            <form method="post" action="{{ route('admin.lockdown.approvals.reject', ['approvalId' => $approval->id]) }}">@csrf
                                <button type="submit" class="ds-btn ds-btn--secondary ds-btn--sm"><x-icon name="x" :size="16" /><span>Reject</span></button>
                            </form>
                        </div>
                    @endif
                </li>
            @endforeach
        </ul>
    </x-ui.card>
@endif
