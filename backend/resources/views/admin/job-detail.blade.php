<x-admin-layout title="Job Detail" heading="Job Detail">
    @php
        $extractConsoleText = static function ($payload, array $paths): string {
            if (! is_array($payload)) {
                return '';
            }
            foreach ($paths as $path) {
                $node = $payload;
                $ok = true;
                foreach (explode('.', $path) as $segment) {
                    if (is_array($node) && array_key_exists($segment, $node)) {
                        $node = $node[$segment];
                    } else {
                        $ok = false;
                        break;
                    }
                }
                if ($ok && is_scalar($node)) {
                    $value = trim((string) $node);
                    if ($value !== '') {
                        return $value;
                    }
                }
            }
            return '';
        };
        $extractValue = static function ($payload, array $paths): string {
            if (! is_array($payload)) {
                return '';
            }
            foreach ($paths as $path) {
                $node = $payload;
                $ok = true;
                foreach (explode('.', $path) as $segment) {
                    if (is_array($node) && array_key_exists($segment, $node)) {
                        $node = $node[$segment];
                    } else {
                        $ok = false;
                        break;
                    }
                }
                if (! $ok) {
                    continue;
                }
                if (is_bool($node)) {
                    return $node ? 'true' : 'false';
                }
                if (is_scalar($node)) {
                    $value = trim((string) $node);
                    if ($value !== '') {
                        return $value;
                    }
                }
            }
            return '';
        };

        $status = strtolower((string) ($job->status ?? ''));
        $statusTone = match ($status) {
            'completed' => 'bg-emerald-100 text-emerald-700',
            'failed', 'non_compliant' => 'bg-rose-100 text-rose-700',
            'running', 'acked' => 'bg-sky-100 text-sky-700',
            default => 'bg-amber-100 text-amber-700',
        };

        $runSummary = [
            'total' => $runs->count(),
            'success' => 0,
            'failed' => 0,
            'active' => 0,
        ];
        $protectionNoticeRuns = $runs->filter(
            fn ($r) => \App\Services\Protection\ProtectionPresenter::resultNotice(is_array($r->result_payload) ? $r->result_payload : null) !== null
        )->count();
        $canOpenProtection = auth()->user()?->hasPermission('protection.view') ?? false;
        $isProtectionJob = \App\Services\Protection\ProtectionActionCatalog::isProtectionJobType($job->job_type);
        foreach ($runs as $r) {
            $rs = strtolower((string) ($r->status ?? ''));
            if ($rs === 'success') {
                $runSummary['success']++;
            } elseif (in_array($rs, ['failed', 'non_compliant'], true)) {
                $runSummary['failed']++;
            } elseif (in_array($rs, ['pending', 'acked', 'running'], true)) {
                $runSummary['active']++;
            }
        }
    @endphp
    <style>
        .jd-shell {
            --jd-border: #d7deea;
            --jd-panel-bg: #ffffff;
            --jd-panel-muted: #f8fafc;
            --jd-panel-strong: #eef2f7;
            --jd-subtle-text: #64748b;
            --jd-heading-text: #0f172a;
            --jd-body-text: #334155;
            --jd-shadow: 0 18px 40px rgba(15, 23, 42, 0.07);
        }

        html[data-theme="dark"] .jd-shell {
            --jd-border: #334155;
            --jd-panel-bg: #0f172a;
            --jd-panel-muted: #111c2d;
            --jd-panel-strong: #162235;
            --jd-subtle-text: #94a3b8;
            --jd-heading-text: #e2e8f0;
            --jd-body-text: #cbd5e1;
            --jd-shadow: 0 24px 60px rgba(2, 6, 23, 0.4);
        }

        .jd-shell .jd-panel,
        .jd-shell .jd-card {
            border: 1px solid var(--jd-border);
            background: var(--jd-panel-bg);
            box-shadow: var(--jd-shadow);
        }

        .jd-shell .jd-block,
        .jd-shell .jd-chip,
        .jd-shell .jd-pre,
        .jd-shell .jd-secondary-btn,
        .jd-shell .jd-run-card,
        .jd-shell .jd-failure {
            border-color: var(--jd-border) !important;
            background: var(--jd-panel-muted) !important;
        }

        .jd-shell .jd-label,
        .jd-shell .jd-mono,
        .jd-shell .jd-empty {
            color: var(--jd-subtle-text) !important;
        }

        html[data-theme="dark"] .jd-shell .text-slate-900 {
            color: var(--jd-heading-text) !important;
        }

        html[data-theme="dark"] .jd-shell .text-slate-800,
        html[data-theme="dark"] .jd-shell .text-slate-700,
        html[data-theme="dark"] .jd-shell .text-slate-600 {
            color: var(--jd-body-text) !important;
        }

        html[data-theme="dark"] .jd-shell .text-slate-500 {
            color: var(--jd-subtle-text) !important;
        }

        html[data-theme="dark"] .jd-shell .bg-white,
        html[data-theme="dark"] .jd-shell .bg-slate-50,
        html[data-theme="dark"] .jd-shell .bg-slate-100 {
            background-color: var(--jd-panel-muted) !important;
        }

        html[data-theme="dark"] .jd-shell .border-slate-200,
        html[data-theme="dark"] .jd-shell .border-slate-300 {
            border-color: var(--jd-border) !important;
        }

        html[data-theme="dark"] .jd-shell .border-rose-200 {
            border-color: rgba(251, 113, 133, 0.35) !important;
        }

        html[data-theme="dark"] .jd-shell .bg-rose-50 {
            background-color: rgba(127, 29, 29, 0.24) !important;
        }

        html[data-theme="dark"] .jd-shell .text-rose-900 {
            color: #fecdd3 !important;
        }

        html[data-theme="dark"] .jd-shell .text-rose-800,
        html[data-theme="dark"] .jd-shell .text-rose-700 {
            color: #fda4af !important;
        }

        html[data-theme="dark"] .jd-shell .hover\:bg-slate-50:hover {
            background-color: var(--jd-panel-strong) !important;
        }
    </style>
<div class="jd-shell space-y-4">
        @include('partials.modern-desk.ops-job-detail')
        @php
            $statusBadgeTone = match ($status) {
                'completed' => 'success',
                'failed', 'non_compliant' => 'danger',
                'running', 'acked' => 'info',
                default => 'warning',
            };
        @endphp
        <div data-ops-classic>
        <x-ui.page-header :title="\App\Support\Admin\JobTypeLabel::label($job->job_type)" :description="match ((string) ($job->target_type ?? '')) { 'group' => 'Group job', 'device' => 'Device job', default => 'Job' }" :help="'Job '.$job->id.'. Shows the status of this job on each device and lets you retry or cancel it where allowed.'" icon="list-checks">
            <x-ui.badge :tone="$statusBadgeTone" :label="\App\Support\Admin\JobTypeLabel::statusLabel($job->status)" />
            @unless($isProtectionJob)
            <form method="POST" action="{{ route('admin.jobs.rerun', $job->id) }}" onsubmit="return confirm('Re-run this job with the same payload and target?');">
                @csrf
                <x-ui.button variant="primary" icon="refresh-cw" type="submit">Re-run Job</x-ui.button>
            </form>
            @endunless
            <x-ui.button variant="secondary" icon="arrow-left" :href="route('admin.jobs')">Back to Jobs</x-ui.button>
        </x-ui.page-header>
        </div>

        @if($protectionNoticeRuns > 0)
            <section class="rounded-2xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 jd-reveal jd-notice" id="protection-notice-banner">
                <p class="font-semibold">Workstation Protection: this change will be discarded at restart.</p>
                <p class="mt-1 text-xs">{{ $protectionNoticeRuns }} of {{ $runs->count() }} {{ \Illuminate\Support\Str::plural('run', $runs->count()) }} reported that the device was protected while this ran. Everything written to a protected volume is thrown away at the next restart, so the change will not last. Use a maintenance window to make changes that stay.
                    @if($canOpenProtection)<a href="{{ route('admin.protection.schedules', ['tab' => 'now']) }}" class="font-semibold underline">Open Maintenance Schedules</a>@endif</p>
            </section>
        @endif

        @if ($approval['status'] !== 'not_required')
            <section class="rounded-2xl border {{ $job->status === \App\Services\Jobs\PrivilegedJobApproval::STATUS ? 'border-amber-300 bg-amber-50 text-amber-900' : 'border-slate-200 bg-white text-slate-800' }} p-4 text-sm space-y-2" data-job-approval="{{ $approval['status'] }}">
                <p class="font-semibold">
                    @if ($job->status === \App\Services\Jobs\PrivilegedJobApproval::STATUS)
                        This command runs as SYSTEM on the devices. It is held until an administrator confirms it with their password.
                    @elseif ($approval['status'] === 'approved')
                        Confirmed with the administrator's password.
                    @elseif ($approval['status'] === 'rejected')
                        Refused. The job was canceled.
                    @else
                        Command job.
                    @endif
                </p>
                @if ($approval['approval'])
                    <p class="text-xs">Reason given: <span translate="no">{{ $approval['approval']->reason }}</span></p>
                    @if ($approval['approval']->decision_note && $approval['approval']->decision_note !== $approval['approval']->reason)<p class="text-xs">Decision: <span translate="no">{{ $approval['approval']->decision_note }}</span></p>@endif
                @endif
                <div><p class="text-xs font-medium">Script (passwords and tokens masked)</p><pre class="mt-1 max-h-64 overflow-auto rounded bg-slate-900 p-2 text-xs text-slate-100">{{ $script }}</pre></div>
                @if ($job->status === \App\Services\Jobs\PrivilegedJobApproval::STATUS && $canPrivileged)
                    <form method="POST" action="{{ route('admin.jobs.approval.decide', $job->id) }}" class="flex flex-wrap items-end gap-2" data-job-decide>
                        @csrf
                        <input class="ds-input text-xs" name="reason" required minlength="5" maxlength="1000" placeholder="Why this command must run on these devices">
                        <x-ui.confirm-password />
                        <x-ui.button size="sm" variant="primary" type="submit" name="decision" value="approve">Confirm and run</x-ui.button>
                        <x-ui.button size="sm" variant="danger" type="submit" name="decision" value="reject" formnovalidate>Refuse</x-ui.button>
                    </form>
                    @error('approval')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                @elseif ($job->status === \App\Services\Jobs\PrivilegedJobApproval::STATUS)
                    <p class="text-xs">Only people with the policies.privileged_execute permission can confirm this command.</p>
                @endif
            </section>
        @endif

        <div data-ops-classic>
        <x-ui.hero :tone="$statusBadgeTone === 'info' ? 'accent' : $statusBadgeTone" :icon="['success' => 'circle-check', 'danger' => 'circle-x', 'info' => 'refresh-cw', 'warning' => 'clock'][$statusBadgeTone]"
            :title="\App\Support\Admin\JobTypeLabel::statusLabel($job->status)" :eyebrow="\App\Support\Admin\JobTypeLabel::label($job->job_type)"
            :text="$runSummary['failed'] > 0 ? 'Open a failed run below to see what went wrong.' : ($runSummary['active'] > 0 ? 'Devices pick this up when they next check in.' : ($runSummary['total'] === 0 ? 'No device has reported on this job yet.' : 'Every run has finished.'))" data-job-summary>
        </x-ui.hero>
        </div>

        <section class="ds-stats" data-ops-classic>
            <x-ui.stat label="Target Type" :value="\App\Support\Admin\JobTypeLabel::targetTypeLabel($job->target_type)" icon="server" />
            <x-ui.stat label="Priority" :value="$job->priority" icon="layers" />
            <x-ui.stat label="Runs Total" :value="$runSummary['total']" icon="list-checks" />
            <x-ui.stat label="Runs Success" :value="$runSummary['success']" icon="circle-check" />
            <x-ui.stat label="Runs Failed" :value="$runSummary['failed']" icon="circle-x" :tone="$runSummary['failed'] > 0 ? 'danger' : null" />
        </section>

        <section class="grid gap-4 xl:grid-cols-3 jd-reveal">
            <x-ui.card title="Job Metadata" icon="info" class="xl:col-span-1" data-ops-classic>
                <div class="space-y-3 text-sm">
                    @if (filled($targetName ?? null))
                        <div>
                            <p class="jd-label">{{ (string) $job->target_type === 'group' ? 'Group' : 'Device' }}</p>
                            <p class="mt-1 text-slate-800"><a href="{{ $targetUrl }}" class="underline" translate="no">{{ $targetName }}</a></p>
                        </div>
                    @endif
                    <div>
                        <p class="jd-label">Target ID</p>
                        <p class="jd-mono mt-1 text-xs text-slate-700 break-all">{{ $job->target_id }}</p>
                    </div>
                    <div>
                        <p class="jd-label">Created</p>
                        <p class="mt-1 text-slate-800">{{ $job->created_at?->isoFormat('YYYY-MM-DD HH:mm') }}</p>
                    </div>
                    <div>
                        <p class="jd-label">Updated</p>
                        <p class="mt-1 text-slate-800">{{ $job->updated_at?->isoFormat('YYYY-MM-DD HH:mm') }}</p>
                    </div>
                    <div>
                        <p class="jd-label">Current Status</p>
                        <p class="mt-1"><x-ui.badge :tone="$statusBadgeTone" :label="\App\Support\Admin\JobTypeLabel::statusLabel($job->status)" /></p>
                    </div>
                </div>
            </x-ui.card>
            <x-ui.card title="Payload" description="Original payload dispatched with this job." icon="file-text" class="xl:col-span-2">
                <pre class="jd-pre max-h-[24rem] overflow-auto whitespace-pre-wrap break-all rounded-xl border border-slate-200 bg-white p-3 text-xs">{{ json_encode(\App\Services\Policies\PolicyCommandRedactor::redactDeep(\App\Services\Protection\ProtectionPresenter::jobPayload($job->job_type, $job->payload)), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
            </x-ui.card>
        </section>

        <x-ui.card title="Run Outcomes" description="Detailed execution timeline per target endpoint." icon="history" class="jd-reveal">
            <x-slot:actions>
                <span class="jd-chip rounded-full bg-slate-100 px-2 py-1 text-xs text-slate-600">{{ $runs->count() }} {{ $runs->count() === 1 ? 'run' : 'runs' }}</span>
            </x-slot:actions>
            <ol class="ds-timeline">
                @forelse($runs as $run)
                    @php
                        $payload = is_array($run->result_payload) ? $run->result_payload : [];
                        $stdout = $extractConsoleText($payload, ['result.StdOut', 'StdOut', 'stdout', 'output']);
                        $stderr = $extractConsoleText($payload, ['result.StdErr', 'StdErr', 'stderr', 'error_output']);
                        $resultError = $extractValue($payload, ['error', 'result.error', 'message', 'result.message']);
                        $rollbackAttempted = $extractValue($payload, ['rollback_attempted']);
                        $rollbackExitCode = $extractValue($payload, ['rollback_exit_code']);
                        $rollbackStdErr = $extractConsoleText($payload, ['rollback_stderr', 'result.rollback_stderr']);
                        $protectionNotice = \App\Services\Protection\ProtectionPresenter::resultNotice($payload);
                        $errorHeadline = trim((string) ($run->last_error ?: $resultError));
                        $runStatus = strtolower((string) ($run->status ?? ''));
                        $isFailed = in_array($runStatus, ['failed', 'non_compliant'], true);
                        $runTone = match ($runStatus) {
                            'success' => 'success',
                            'failed', 'non_compliant' => 'danger',
                            'running', 'acked' => 'info',
                            default => 'warning',
                        };
                    @endphp

                    <x-ui.timeline-item :tone="$runTone">
                    <details id="run-{{ $run->id }}" class="jd-run-card rounded-xl border border-slate-200 bg-white p-3" {{ $isFailed ? 'open' : '' }}>
                        <summary class="list-none cursor-pointer">
                            <div class="flex flex-wrap items-start justify-between gap-2">
                                <div>
                                    <p class="jd-mono text-xs text-slate-500">{{ $run->id }}</p>
                                    <p class="mt-1 text-sm font-medium text-slate-900">
                                        @if(isset($deviceNames[$run->device_id]))<span translate="no">{{ $deviceNames[$run->device_id] }}</span>@else Unknown Device @endif
                                        <span class="jd-mono text-xs text-slate-500">({{ $run->device_id }})</span>
                                    </p>
                                    <p class="mt-1 text-xs text-slate-500"><span>Attempt</span> {{ $run->attempt_count ?? 0 }} | <span>Updated</span> {{ $run->updated_at?->isoFormat('YYYY-MM-DD HH:mm') }}</p>
                                </div>
                                <div class="text-right">
                                    <p><x-ui.badge :tone="$runTone" :label="\App\Support\Admin\JobTypeLabel::statusLabel($run->status)" /></p>
                                    @if($protectionNotice)
                                        <p class="mt-1"><x-ui.badge tone="warning" label="discarded at restart" /></p>
                                    @endif
                                    @if($isFailed && ! $isProtectionJob)
                                        <form method="POST" action="{{ route('admin.job-runs.rerun', $run->id) }}" class="mt-2" onsubmit="return confirm('Re-run this failed run for this device?');">
                                            @csrf
                                            <x-ui.button type="submit" size="sm" icon="refresh-cw">Re-run This Run</x-ui.button>
                                        </form>
                                    @endif
                                </div>
                            </div>
                        </summary>

                        @if($protectionNotice)
                            <div class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-xs text-amber-900" data-protection-notice>
                                <p class="font-semibold">This change will be discarded at restart. Use a maintenance window.</p>
                                <p class="mt-1">{{ $protectionNotice['message'] ?? 'The device was protected while this job ran, so what it changed on a protected volume is thrown away at the next restart.' }}</p>
                                <p class="mt-1 text-amber-800">Notice <span class="font-mono">{{ $protectionNotice['code'] }}</span>@if($protectionNotice['effective_state']), device state reported when it ran: <span class="font-mono">{{ $protectionNotice['effective_state'] }}</span>@endif.
                                    @if($canOpenProtection)<a href="{{ route('admin.protection.schedules', ['tab' => 'now']) }}" class="font-semibold underline">Run it inside a maintenance window</a>@endif</p>
                            </div>
                        @endif

                        @if($isFailed)
                            <div class="jd-failure mt-3 rounded-lg border border-rose-200 bg-rose-50 p-3 text-xs">
                                <p class="font-semibold text-rose-800">Failure Diagnostics</p>
                                <p class="mt-1 text-rose-700">{{ $errorHeadline !== '' ? $errorHeadline : 'No explicit error message was captured.' }}</p>
                                @if($trustHint = \App\Support\Admin\AgentTrustHint::forError($run->last_error))
                                    <p class="mt-1 rounded border border-amber-300 bg-amber-50 px-2 py-1 text-amber-900" data-trust-hint>{{ $trustHint }}</p>
                                @endif
                                <div class="mt-2 grid gap-1 text-rose-800 sm:grid-cols-2">
                                    <p><span class="font-semibold">Exit Code:</span> {{ $run->exit_code ?? '-' }}</p>
                                    <p><span class="font-semibold">Started:</span> {{ $run->started_at ?: '-' }}</p>
                                    <p><span class="font-semibold">Finished:</span> {{ $run->finished_at ?: '-' }}</p>
                                    <p><span class="font-semibold">Next Retry:</span> {{ $run->next_retry_at ?: '-' }}</p>
                                    <p><span class="font-semibold">Rollback Attempted:</span> {{ $rollbackAttempted !== '' ? $rollbackAttempted : '-' }}</p>
                                    @if($rollbackExitCode !== '')
                                        <p><span class="font-semibold">Rollback Exit Code:</span> {{ $rollbackExitCode }}</p>
                                    @endif
                                </div>
                                @if($rollbackStdErr !== '')
                                    <div class="mt-2">
                                        <p class="mb-1 font-semibold text-rose-800">Rollback StdErr</p>
                                        <pre class="jd-pre max-h-44 overflow-auto whitespace-pre-wrap rounded border border-rose-200 bg-white p-2 text-[11px] text-rose-900">{{ $rollbackStdErr }}</pre>
                                    </div>
                                @endif
                            </div>
                        @endif

                        <div class="mt-3 grid gap-3 text-xs lg:grid-cols-2">
                            <div class="jd-block rounded-lg border border-slate-200 bg-slate-50 p-2">
                                <p><span class="font-semibold">Acked:</span> {{ $run->acked_at ?: '-' }}</p>
                                <p><span class="font-semibold">Started:</span> {{ $run->started_at ?: '-' }}</p>
                                <p><span class="font-semibold">Finished:</span> {{ $run->finished_at ?: '-' }}</p>
                                <p><span class="font-semibold">Next Retry:</span> {{ $run->next_retry_at ?: '-' }}</p>
                                <p><span class="font-semibold">Exit Code:</span> {{ $run->exit_code ?? '-' }}</p>
                                <p><span class="font-semibold">Last Error:</span> {{ \App\Services\Policies\PolicyCommandRedactor::redact((string) $run->last_error) ?: '-' }}</p>
                            </div>
                            <div>
                                <p class="mb-1 font-semibold">Result Payload</p>
                                <pre class="jd-pre max-h-56 overflow-auto whitespace-pre-wrap break-all rounded border border-slate-200 bg-white p-2">{{ json_encode(\App\Services\Policies\PolicyCommandRedactor::redactDeep($run->result_payload), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                            </div>
                        </div>

                        <div class="mt-3 grid gap-3 text-xs lg:grid-cols-2">
                            <div>
                                <p class="mb-1 font-semibold">Console StdOut</p>
                                <pre class="jd-pre max-h-72 overflow-auto whitespace-pre-wrap break-all rounded border border-slate-200 bg-white p-2">{{ $stdout !== '' ? $stdout : '-' }}</pre>
                            </div>
                            <div>
                                <p class="mb-1 font-semibold">Console StdErr</p>
                                <pre class="jd-pre max-h-72 overflow-auto whitespace-pre-wrap break-all rounded border border-slate-200 bg-white p-2">{{ $stderr !== '' ? $stderr : '-' }}</pre>
                            </div>
                        </div>

                        <div class="mt-3">
                            <p class="mb-1 text-xs font-semibold">Events</p>
                            <div class="max-h-52 space-y-2 overflow-auto">
                                @forelse(($eventsByRun[$run->id] ?? collect()) as $event)
                                    <div class="jd-block rounded border border-slate-200 bg-slate-50 p-2 text-xs">
                                        <p>{{ $event->event_type }} | {{ $event->created_at }}</p>
                                        <pre class="jd-pre mt-1 overflow-auto whitespace-pre-wrap break-all rounded border border-slate-200 bg-white p-2">{{ json_encode(\App\Services\Policies\PolicyCommandRedactor::redactDeep($event->event_payload), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                                    </div>
                                @empty
                                    <p class="jd-empty text-xs text-slate-500">No events for this run.</p>
                                @endforelse
                            </div>
                        </div>
                    </details>
                    </x-ui.timeline-item>
                @empty
                    <li class="list-none"><x-ui.empty icon="history" title="No runs found for this job." text="A run appears here when a device picks the job up." /></li>
                @endforelse
            </ol>
        </x-ui.card>
    </div>
</x-admin-layout>
