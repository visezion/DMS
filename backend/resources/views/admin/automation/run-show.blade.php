<x-admin-layout title="Automation run" heading="Automation run">
    @php
        $L = \App\Support\AutomationLabels::class;
        $runName = ! empty($run->definition['name']) ? $run->definition['name'] : 'Workflow';
        $titleHtml = ! empty($run->definition['name']) ? new \Illuminate\Support\HtmlString('<span translate="no">'.e($run->definition['name']).'</span>'.($run->dry_run ? ' (dry run)' : '')) : ('Workflow'.($run->dry_run ? ' (dry run)' : ''));
        $stepTone = static function (?string $status): string {
            return match (strtolower((string) $status)) {
                'succeeded', 'completed', 'success' => 'success',
                'failed', 'timed_out', 'rejected' => 'danger',
                'awaiting_approval' => 'warning',
                'running', 'pending', 'waiting' => 'info',
                default => 'neutral',
            };
        };
    @endphp
    @include('partials.modern-desk.automation-runs', ['part' => 'run'])
    <div data-au-classic><x-ui.page-header :title="$titleHtml" :description="'Workflow run · '.$L::status($run->status)" help="Shows every step of this run and what became of it. Dry runs never change anything." icon="history">
        <x-ui.button :href="route('admin.automation.runs')">All runs</x-ui.button>
    </x-ui.page-header></div>
    @if (session('status'))<x-ui.alert tone="success" data-status>{{ session('status') }}</x-ui.alert>@endif
    @if ($errors->any())<x-ui.alert tone="danger" data-errors>@foreach ($errors->all() as $m)<p>{{ $m }}</p>@endforeach</x-ui.alert>@endif
    @if ($run->dry_run)<x-ui.alert tone="info" data-dry-run>This was a dry run. Steps that would change something were only simulated; nothing was sent or changed.</x-ui.alert>@endif
    @if ($run->error)<x-ui.alert tone="warning" data-run-error>{{ $run->error }}</x-ui.alert>@endif

    @if ($run->status === 'awaiting_approval' && $approval)
        <x-ui.hero tone="warning" icon="user-check" title="Approval needed" :text="$approval->reason" data-approval>
            <p class="text-xs" style="color:var(--ds-text-2)"><span>Approval expires</span> <span translate="no">{{ optional($approval->expires_at)->diffForHumans() }}</span>. <span translate="no">{{ $run->device_count }}</span> <span>device(s) in this run.</span> <span>Confirm with your password to approve it.</span></p>
            @if ($can['run'])
                <form method="post" class="mt-3 flex flex-wrap items-center gap-2">@csrf
                    <input name="note" maxlength="300" placeholder="Note (optional)" class="ds-input" style="max-width:20rem">
                    <x-ui.confirm-password />
                    <button formaction="{{ route('admin.automation.runs.decide', [$run->id, 'approve']) }}" class="ds-btn ds-btn--primary ds-btn--sm" data-approve>Approve</button>
                    <button formaction="{{ route('admin.automation.runs.decide', [$run->id, 'reject']) }}" class="ds-btn ds-btn--danger ds-btn--sm" data-reject formnovalidate>Reject</button>
                </form>
            @endif
        </x-ui.hero>
    @endif

    <section class="ds-stats" data-au-classic>
        <x-ui.stat label="Status" :value="$L::status($run->status)" icon="activity" :tone="$stepTone($run->status) === 'danger' ? 'danger' : ($stepTone($run->status) === 'success' ? 'success' : ($stepTone($run->status) === 'warning' ? 'warning' : null))" />
        <x-ui.stat label="Steps" :value="$steps->count()" icon="list-checks" :no-translate="true" />
        <x-ui.stat label="Devices" :value="$run->device_count" icon="laptop" :no-translate="true" />
    </section>

    <x-ui.card title="Steps" icon="list-checks" data-steps data-au-classic>
        @if ($steps->isEmpty())
            <x-ui.empty title="No step has run yet." text="Steps appear here as the run reaches them." icon="list-checks" />
        @else
            <ol class="ds-timeline">
                @foreach ($steps as $s)
                    <x-ui.timeline-item :tone="$stepTone($s->status)" data-step-row>
                        <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                            <span><code>{{ $s->step_id }}</code> <code style="color:var(--ds-muted)">{{ $s->action }}</code>@if ($s->simulated) <x-ui.badge tone="info" icon="flask-conical" label="Simulated" />@endif</span>
                            <span class="flex flex-wrap items-center gap-2"><x-intelligence.level :value="$s->status" :label="$L::status($s->status)" />@if ($s->attempt > 1)<span class="ds-chip"><span>attempt</span> <span translate="no">{{ $s->attempt }}</span></span>@endif</span>
                        </div>
                        @if ($s->message)<p class="mt-0.5 text-xs" style="color:var(--ds-muted)">{{ $s->message }}</p>@endif
                    </x-ui.timeline-item>
                @endforeach
            </ol>
        @endif
    </x-ui.card>

    @if ($can['run'] && ! $run->isFinished())
        <section class="rounded-2xl border border-rose-200 bg-white p-5 shadow-sm dark:border-rose-400/30">
            <h3 class="flex items-center gap-2 font-semibold"><x-icon name="triangle-alert" :size="16" /><span>Cancel this run</span></h3>
            <form method="post" action="{{ route('admin.automation.runs.cancel', $run->id) }}" class="mt-3">@csrf<x-ui.button type="submit" variant="danger">Cancel this run</x-ui.button></form>
        </section>
    @endif
</x-admin-layout>
