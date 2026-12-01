{{-- Inputs: $approvals (pending LockdownApproval collection), $can (array), $userId --}}
@if ($approvals->isNotEmpty())
    <section class="rounded-2xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950" data-lockdown-approvals>
        <h3 class="text-base font-semibold">Waiting for a second person</h3>
        <p class="mt-1 text-xs">Enforce and changes to an enforcing policy need approval by someone other than the person who asked. Nothing is blocked before then.</p>
        <ul class="mt-3 space-y-3">
            @foreach ($approvals as $approval)
                @php $mine = (int) $approval->requested_by === (int) $userId; @endphp
                <li class="rounded-xl border border-amber-200 bg-white p-3 text-slate-800" data-approval="{{ $approval->display_id }}">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="pr-mono text-xs font-semibold">{{ $approval->display_id }}</span>
                        <x-protection.badge tone="{{ $approval->kind === 'enforce' ? 'rose' : 'amber' }}">{{ $approval->kind === 'enforce' ? 'Switch to enforce' : 'Allow another app while enforcing' }}</x-protection.badge>
                    </div>
                    <p class="mt-1 text-xs text-slate-600">Asked by {{ $approval->requested_by_label ?? 'someone' }} {{ $approval->created_at?->diffForHumans() }}. {{ $approval->reason }}</p>
                    @if ($can['enforce'] ?? false)
                        @if ($mine && config('lockdown.require_second_person', true))
                            <p class="mt-2 text-xs font-medium">You asked for this, so someone else has to approve it.</p>
                        @else
                            <div class="mt-3 flex flex-wrap gap-2">
                                <form method="post" action="{{ route('admin.lockdown.approvals.approve', ['approvalId' => $approval->id]) }}">@csrf
                                    <button type="submit" class="pr-btn pr-btn-primary pr-btn-sm" data-approve>Approve and publish</button>
                                </form>
                                <form method="post" action="{{ route('admin.lockdown.approvals.reject', ['approvalId' => $approval->id]) }}">@csrf
                                    <button type="submit" class="pr-btn pr-btn-secondary pr-btn-sm">Reject</button>
                                </form>
                            </div>
                        @endif
                    @endif
                </li>
            @endforeach
        </ul>
    </section>
@endif
