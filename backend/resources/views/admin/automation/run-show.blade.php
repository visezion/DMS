<x-admin-layout title="Automation run" heading="Automation run">
    @php
        $L = \App\Support\AutomationLabels::class;
        $runName = ! empty($run->definition['name']) ? $run->definition['name'] : 'Workflow';
        $titleHtml = ! empty($run->definition['name']) ? new \Illuminate\Support\HtmlString('<span translate="no">'.e($run->definition['name']).'</span>'.($run->dry_run ? ' (dry run)' : '')) : ('Workflow'.($run->dry_run ? ' (dry run)' : ''));
    @endphp
    <x-ui.page-header :title="$titleHtml" :description="'Workflow run · '.$L::status($run->status)" help="Shows every step of this run and what became of it. Dry runs never change anything." icon="history">
        <x-ui.button :href="route('admin.automation.runs')">All runs</x-ui.button>
    </x-ui.page-header>
    @if (session('status'))<x-ui.alert tone="success" data-status>{{ session('status') }}</x-ui.alert>@endif
    @if ($errors->any())<x-ui.alert tone="danger" data-errors>@foreach ($errors->all() as $m)<p>{{ $m }}</p>@endforeach</x-ui.alert>@endif
    @if ($run->dry_run)<x-ui.alert tone="info" data-dry-run>This was a dry run. Steps that would change something were only simulated; nothing was sent or changed.</x-ui.alert>@endif
    @if ($run->error)<x-ui.alert tone="warning" data-run-error>{{ $run->error }}</x-ui.alert>@endif

    @if ($run->status === 'awaiting_approval' && $approval)
        <div class="mb-4 rounded-2xl border border-amber-200 bg-amber-50 p-4" data-approval>
            <p class="font-semibold">Approval needed</p>
            <p class="mt-1 text-sm">{{ $approval->reason }}</p>
            <p class="mt-1 text-xs text-slate-600"><span>Approval expires</span> <span translate="no">{{ optional($approval->expires_at)->diffForHumans() }}</span>. <span translate="no">{{ $run->device_count }}</span> <span>device(s) in this run.</span> <span>Confirm with your password to approve it.</span></p>
            @if ($can['run'])
                <form method="post" class="mt-2 flex flex-wrap items-center gap-2">@csrf
                    <input name="note" maxlength="300" placeholder="Note (optional)" class="rounded border border-slate-300 px-2 py-1 text-sm">
                    <x-ui.confirm-password />
                    <button formaction="{{ route('admin.automation.runs.decide', [$run->id, 'approve']) }}" class="ds-btn ds-btn--primary ds-btn--sm" data-approve>Approve</button>
                    <button formaction="{{ route('admin.automation.runs.decide', [$run->id, 'reject']) }}" class="ds-btn ds-btn--danger ds-btn--sm" data-reject formnovalidate>Reject</button>
                </form>
            @endif
        </div>
    @endif

    @if ($can['run'] && ! $run->isFinished())
        <form method="post" action="{{ route('admin.automation.runs.cancel', $run->id) }}" class="mb-4">@csrf<x-ui.button type="submit" variant="danger">Cancel this run</x-ui.button></form>
    @endif

    <div class="rounded-2xl border border-slate-200 bg-white p-4" data-steps>
        <h3 class="mb-2 font-semibold">Steps</h3>
        @forelse ($steps as $s)
            <div class="border-t border-slate-100 py-2 text-sm first:border-t-0" data-step-row>
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span><code>{{ $s->step_id }}</code> <code class="text-slate-600">{{ $s->action }}</code>@if ($s->simulated) <span class="rounded bg-sky-100 px-1 text-xs text-sky-800">Simulated</span>@endif</span>
                    <span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs"><span>{{ $L::status($s->status) }}</span>@if ($s->attempt > 1), <span>attempt</span> <span translate="no">{{ $s->attempt }}</span>@endif</span>
                </div>
                @if ($s->message)<p class="mt-0.5 text-xs text-slate-600">{{ $s->message }}</p>@endif
            </div>
        @empty
            <p class="text-sm text-slate-600">No step has run yet.</p>
        @endforelse
    </div>
</x-admin-layout>
