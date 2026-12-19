<x-admin-layout title="Remediation Queue" heading="Remediation Queue">
    @php
        $plansTotal = (int) ($metrics['plans_total'] ?? 0);
        $pendingApproval = (int) ($metrics['pending_approval'] ?? 0);
        $executing = (int) ($metrics['executing'] ?? 0);
        $rollbacksAvailable = (int) ($metrics['rollbacks_available'] ?? 0);
        $heroBadges = [
            ['class' => 'ei-chip ei-chip-primary', 'label' => 'Plans: '.$plansTotal],
            ['class' => 'ei-chip', 'label' => 'Pending approval: '.$pendingApproval],
            ['class' => 'ei-chip', 'label' => 'Executing: '.$executing],
        ];
        $heroActions = [
            ['href' => route('admin.intelligence.approvals'), 'label' => 'Open Approvals'],
            ['href' => route('admin.intelligence.actions'), 'label' => 'Open Action History'],
            ['href' => route('admin.intelligence.risk'), 'label' => 'Open Risk'],
            ['href' => route('admin.intelligence.autonomy'), 'label' => 'Open Autonomy'],
        ];
        if ($pendingApproval > 0) {
            $heroTone = 'warning';
            $heroState = ['tone' => 'warning', 'label' => 'Plans are waiting for approval'];
        } elseif ($executing > 0) {
            $heroTone = 'accent';
            $heroState = ['tone' => 'info', 'label' => 'Plans are running'];
        } elseif ($plansTotal > 0) {
            $heroTone = 'success';
            $heroState = ['tone' => 'success', 'label' => 'Nothing is waiting'];
        } else {
            $heroTone = 'neutral';
            $heroState = ['tone' => 'neutral', 'label' => 'No remediation plans yet'];
        }
        $summaryCards = [
            ['label' => 'Plans Total', 'value' => $plansTotal, 'icon' => 'wrench', 'description' => 'All remediation plans currently tracked.'],
            ['label' => 'Pending Approval', 'value' => $pendingApproval, 'icon' => 'user-check', 'tone' => $pendingApproval > 0 ? 'warning' : null, 'description' => 'Plans waiting for a human decision.'],
            ['label' => 'Executing', 'value' => $executing, 'icon' => 'play', 'tone' => $executing > 0 ? 'info' : null, 'description' => 'Plans currently being carried out.'],
            ['label' => 'Rollbacks Available', 'value' => $rollbacksAvailable, 'icon' => 'undo-2', 'tone' => 'success', 'description' => 'Actions that can be reversed if needed.'],
        ];
        $planGuidance = static function (?string $status): string {
            return match (strtolower((string) $status)) {
                'pending_approval' => 'Approve this plan before execution can begin.',
                'executing', 'running' => 'Execution is in progress. Monitor result updates before making more changes.',
                'approved', 'validated', 'ready' => 'This plan is ready for execution when you confirm the target and action list.',
                'failed' => 'Review the related results and consider rollback or manual intervention.',
                default => 'Review the action list, then validate or execute as needed.',
            };
        };
        $nextStep = static function (?string $status): array {
            return match (strtolower((string) $status)) {
                'pending_approval' => [
                    'label' => 'Approve this plan',
                    'short' => 'Review and run fixes',
                    'description' => 'A human decision is required before it can run.',
                ],
                'approved', 'validated', 'ready' => [
                    'label' => 'Execute when ready',
                    'description' => 'The plan has passed review and is ready to run.',
                ],
                'executing', 'running', 'queued' => [
                    'label' => 'Monitor progress',
                    'description' => 'Wait for results before retrying or changing direction.',
                ],
                'failed' => [
                    'label' => 'Review the failure',
                    'description' => 'Check the result log and decide whether rollback is needed.',
                ],
                default => [
                    'label' => 'Validate first',
                    'description' => 'Confirm scope and action safety before approving or executing.',
                ],
            };
        };
        $statusBadgeTone = static function (?string $status): string {
            return match (strtolower((string) $status)) {
                'pending_approval', 'rolled_back' => 'warning',
                'executing', 'running', 'queued' => 'info',
                'approved', 'validated', 'ready', 'succeeded', 'success', 'completed', 'executed' => 'success',
                'failed', 'rejected', 'error' => 'danger',
                default => 'neutral',
            };
        };
        $riskBadgeTone = static function (?string $risk): string {
            return match (strtolower((string) $risk)) {
                'critical', 'high' => 'danger',
                'medium', 'moderate' => 'warning',
                default => 'success',
            };
        };
    @endphp

    <div class="endpoint-intelligence-shell space-y-5">
        @include('admin.endpoint-intelligence.partials.overview-hero', [
            'heroIcon' => 'wrench',
            'heroTone' => $heroTone,
            'heroState' => $heroState,
            'eyebrow' => 'Remediation',
            'title' => 'Review, approve, execute, and roll back response actions',
            'description' => 'This page is the operational queue for remediation plans. Use it to validate a plan, approve it when required, execute it safely, and monitor recent outcomes.',
            'badges' => $heroBadges,
            'actions' => $heroActions,
        ])
        @include('admin.endpoint-intelligence.partials.smart-nav')

        @include('admin.endpoint-intelligence.partials.overview-stats', [
            'cards' => $summaryCards,
        ])

        <section class="grid gap-4 xl:grid-cols-[1.1fr,0.9fr]">
            <x-ui.card data-ei-classic title="One simple flow for every plan" description="How To Use This Page" icon="list-checks">
                <ol class="ds-steps">
                    <x-ui.step number="1" state="current" title="Review">Open the plan card and confirm the target, risk, and actions.</x-ui.step>
                    <x-ui.step number="2" title="Decide">Validate first. Approve only if the plan is waiting for human review.</x-ui.step>
                    <x-ui.step number="3" title="Act">Execute when ready, then confirm the result or roll back if needed.</x-ui.step>
                </ol>
            </x-ui.card>
            <x-ui.card title="Operator focus" description="What Needs Attention" icon="target">
                <div class="space-y-3 text-sm">
                    <x-ui.alert :tone="$pendingApproval > 0 ? 'warning' : 'neutral'">
                        <p class="font-semibold">{{ $pendingApproval }} plan(s) waiting for approval</p>
                        <p>Start with these if you are the reviewer for sensitive or blocked actions.</p>
                    </x-ui.alert>
                    <x-ui.alert :tone="$executing > 0 ? 'info' : 'neutral'">
                        <p class="font-semibold">{{ $executing }} plan(s) currently running</p>
                        <p>Avoid repeated retries until the live result shows success or failure.</p>
                    </x-ui.alert>
                    <x-ui.alert :tone="$rollbacksAvailable > 0 ? 'success' : 'neutral'">
                        <p class="font-semibold">{{ $rollbacksAvailable }} result(s) can be rolled back</p>
                        <p>Use rollback only when the result caused impact or the change needs to be reversed.</p>
                    </x-ui.alert>
                </div>
            </x-ui.card>
        </section>

        <section class="grid gap-5 xl:grid-cols-[1.2fr,0.8fr]">
            <x-ui.card title="Current remediation plans" description="Each card shows what the plan is, where it is in the flow, and the next safe action." icon="wrench">
                <x-slot:actions>
                    <span class="ds-chip">Pending approval {{ $pendingApproval }}</span>
                    <span class="ds-chip">Executing {{ $executing }}</span>
                    <span class="ds-chip">Rollbacks {{ $rollbacksAvailable }}</span>
                </x-slot:actions>
                @if ($plans->isEmpty())
                    <x-ui.empty title="No remediation plans yet." text="Plans are created from the assistant or from autonomous decisions. Ask the assistant for a safe next step." icon="wrench">
                        <x-ui.button variant="secondary" icon="sparkles" :href="route('admin.intelligence.assistant')">Ask AI Assistant</x-ui.button>
                    </x-ui.empty>
                @else
                <div class="space-y-3">
                    @foreach ($plans as $plan)
                        @php
                            $actionCount = $plan->actions->count();
                            $targetCount = $plan->actions
                                ->map(fn ($action) => $action->target_device_id ?? $action->target_group_id)
                                ->filter()
                                ->unique()
                                ->count();
                            $previewActions = $plan->actions
                                ->pluck('action_type')
                                ->filter()
                                ->unique()
                                ->take(3)
                                ->values();
                            $step = $nextStep($plan->status);
                            $normalizedStatus = strtolower((string) $plan->status);
                            $canValidate = ! in_array($normalizedStatus, ['executing', 'running', 'queued'], true);
                            $canApprove = in_array($normalizedStatus, ['pending_approval'], true);
                            $canExecute = in_array($normalizedStatus, ['approved', 'validated', 'ready'], true);
                        @endphp
                        <div class="ds-stat">
                            <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <p class="font-semibold"><span>Remediation plan</span> <span class="font-mono text-xs" translate="no">{{ \Illuminate\Support\Str::substr((string) $plan->id, 0, 8) }}</span></p>
                                        <x-ui.badge :tone="$statusBadgeTone($plan->status)" class="capitalize">{{ \App\Support\EnumLabel::words($plan->status) }}</x-ui.badge>
                                        <x-ui.badge :tone="$riskBadgeTone($plan->risk_level)" icon="shield-alert" class="capitalize"><span>Risk</span> <span>{{ $plan->risk_level }}</span></x-ui.badge>
                                    </div>
                                    <p class="mt-2 text-sm">
                                        <span>{{ $targetCount > 0 ? $actionCount.' action(s) across '.$targetCount.' target(s).' : $actionCount.' action(s), no targets.' }}</span>
                                        <span>Created</span> <span translate="no">{{ optional($plan->created_at)->diffForHumans() }}</span>
                                    </p>
                                    <p class="ds-stat__hint">{{ $planGuidance($plan->status) }}</p>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    @if ($canValidate)
                                        <x-ui.button variant="secondary" size="sm" icon="shield-check" onclick="postJson('{{ route('admin.intelligence.remediation.plans.validate', $plan->id) }}')">Validate</x-ui.button>
                                    @endif
                                    @if ($canApprove)
                                        <x-ui.button variant="primary" size="sm" icon="user-check" onclick="postJson('{{ route('admin.intelligence.remediation.plans.approve', $plan->id) }}')">Approve</x-ui.button>
                                    @endif
                                    @if ($canExecute)
                                        <x-ui.button variant="primary" size="sm" icon="play" onclick="postJson('{{ route('admin.intelligence.remediation.plans.execute', $plan->id) }}')">Execute</x-ui.button>
                                    @endif
                                </div>
                            </div>

                            <div class="mt-4 grid gap-3 lg:grid-cols-3">
                                <div>
                                    <p class="ds-stat__label"><span>Scope</span></p>
                                    <p class="mt-1 text-sm font-semibold">{{ $targetCount === 0 ? 'No targets' : $targetCount.($targetCount === 1 ? ' target' : ' targets') }}</p>
                                    <p class="ds-stat__hint">{{ $actionCount.($actionCount === 1 ? ' action' : ' actions') }} in this plan.</p>
                                </div>
                                <div>
                                    <p class="ds-stat__label"><span>Main Actions</span></p>
                                    @if ($previewActions->isNotEmpty())
                                        <div class="mt-2 flex flex-wrap gap-2">
                                            @foreach ($previewActions as $previewAction)
                                                <span class="ds-chip">{{ \App\Support\EnumLabel::action($previewAction) }}</span>
                                            @endforeach
                                        </div>
                                    @else
                                        <p class="ds-stat__hint">No actions attached yet.</p>
                                    @endif
                                </div>
                                <div>
                                    <p class="ds-stat__label"><span>Next Step</span></p>
                                    <p class="mt-1 text-sm font-semibold">{{ $step['label'] }}</p>
                                    <p class="ds-stat__hint">{{ $step['description'] }}</p>
                                </div>
                            </div>

                            <details class="mt-4">
                                <summary class="cursor-pointer text-sm font-medium">View full action list</summary>
                                <div class="mt-3 grid gap-2">
                                    @foreach ($plan->actions as $action)
                                        <div class="flex flex-wrap items-start justify-between gap-3 rounded-lg border p-3" style="border-color:var(--ds-border)">
                                            <div class="min-w-0">
                                                <p class="text-sm font-semibold">{{ \App\Support\EnumLabel::action($action->action_type) }}</p>
                                                <p class="ds-stat__hint">
                                                    <span>Target:</span> @if($action->target_device_id ?? $action->target_group_id)<span class="font-mono" translate="no">{{ $action->target_device_id ?? $action->target_group_id }}</span>@else<span>n/a</span>@endif
                                                </p>
                                            </div>
                                            <x-ui.badge :tone="$statusBadgeTone($action->status)" class="capitalize">{{ \App\Support\EnumLabel::words($action->status) }}</x-ui.badge>
                                        </div>
                                    @endforeach
                                </div>
                            </details>
                        </div>
                    @endforeach
                </div>
                @endif
            </x-ui.card>

            <x-ui.card title="Latest execution outcomes" description="Use this panel to confirm what happened before you retry, approve another change, or roll back." icon="history">
                @if ($recentResults->isEmpty())
                    <x-ui.empty title="No action results yet." text="Results appear here after a plan has been executed." icon="history" />
                @else
                <div class="space-y-3">
                    @foreach ($recentResults as $result)
                        <div class="ds-stat">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <p class="font-semibold"><span>Action</span> <span class="font-mono text-xs" translate="no">{{ \Illuminate\Support\Str::substr((string) $result->action_id, 0, 8) }}</span></p>
                                        <x-ui.badge :tone="$statusBadgeTone($result->status)" class="capitalize">{{ \App\Support\EnumLabel::words($result->status) }}</x-ui.badge>
                                    </div>
                                    <p class="ds-stat__hint"><span>Job</span> <span class="font-mono" translate="no">{{ $result->job_id ?? '-' }}</span> • <span translate="no">{{ optional($result->created_at)->diffForHumans() }}</span></p>
                                </div>
                                <x-ui.button variant="secondary" size="sm" icon="undo-2" onclick="postJson('{{ route('admin.intelligence.remediation.actions.rollback', $result->action_id) }}')">Rollback</x-ui.button>
                            </div>
                            @if (!empty($result->output_log))
                                <details class="mt-3">
                                    <summary class="cursor-pointer text-xs font-medium">View output log</summary>
                                    <pre class="mt-2 whitespace-pre-wrap text-xs" style="color:var(--ds-text-2)">{{ $result->output_log }}</pre>
                                </details>
                            @endif
                        </div>
                    @endforeach
                </div>
                @endif

                <details class="mt-5">
                    <summary class="cursor-pointer text-sm font-medium">Open live request output</summary>
                    <div class="mt-3">
                        <p class="text-xs" style="color:var(--ds-muted)">Server responses for validate, approve, execute, and rollback appear here.</p>
                        {{-- The empty text is a normal paragraph (a pre element is never translated); the script swaps it for the output. --}}
                        <p id="remediation-output-empty" class="mt-3 rounded-xl border border-slate-200 bg-slate-950 p-4 text-xs text-slate-100">No action output yet.</p>
                        <pre id="remediation-output" class="mt-3 max-w-full overflow-x-auto whitespace-pre-wrap break-all rounded-xl border border-slate-200 bg-slate-950 p-4 text-xs text-slate-100" hidden></pre>
                        <span id="remediation-running" hidden>Running # ...</span>
                    </div>
                </details>
            </x-ui.card>
        </section>
    </div>

    <script>
        async function postJson(url, payload = {}) {
            const output = document.getElementById('remediation-output');
            const emptyNote = document.getElementById('remediation-output-empty');
            const runningText = (document.getElementById('remediation-running')?.textContent || 'Running # ...').trim();
            if (emptyNote) emptyNote.hidden = true;
            output.hidden = false;
            output.textContent = runningText.replace('#', url);

            try {
                const response = await fetch(url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    },
                    body: JSON.stringify(payload),
                });

                const raw = await response.text();
                const json = raw ? JSON.parse(raw) : {};

                if (!response.ok) {
                    output.textContent = JSON.stringify({
                        status: response.status,
                        error: json.message ?? 'Remediation request failed.',
                        details: json.errors ?? json,
                    }, null, 2);
                    return;
                }

                output.textContent = JSON.stringify(json, null, 2);
            } catch (error) {
                output.textContent = JSON.stringify({
                    error: 'Remediation request failed before the server returned JSON.',
                    details: error instanceof Error ? error.message : String(error),
                }, null, 2);
            }
        }
    </script>
</x-admin-layout>
