<x-admin-layout title="Jobs" heading="Job Dispatch Center">
    @php
        $summary = is_array($job_summary ?? null) ? $job_summary : [];
        $totalJobs = (int) ($summary['total'] ?? $jobs->total());
        $activeJobs = (int) ($summary['active'] ?? 0);
        $completedJobs = (int) ($summary['completed'] ?? 0);
        $failedJobs = (int) ($summary['failed'] ?? 0);

        $healthLabel = $failedJobs === 0
            ? 'stable'
            : ($failedJobs < max(3, (int) ceil($totalJobs * 0.15)) ? 'watch' : 'degraded');
        $healthTone = $healthLabel === 'stable'
            ? 'bg-emerald-100 text-emerald-700'
            : ($healthLabel === 'watch' ? 'bg-amber-100 text-amber-700' : 'bg-rose-100 text-rose-700');
        $deviceNameMap = collect($devices ?? [])->pluck('hostname', 'id');
        $groupNameMap = collect($groups ?? [])->pluck('name', 'id');
    @endphp
<style>
    /* The grid column must be allowed to shrink: the timeline table inside is wider than a phone and scrolls inside its own box. */
    .jobs-shell .jobs-reveal { grid-template-columns: minmax(0, 1fr); }
    .jobs-shell .jobs-reveal > * { min-width: 0; }
    @media (min-width: 1280px) { .jobs-shell .jobs-reveal { grid-template-columns: repeat(3, minmax(0, 1fr)); } .jobs-shell .jobs-reveal > .xl\:col-span-2 { grid-column: span 2 / span 2; } }
</style>
<div class="jobs-shell space-y-4">
        @include('partials.modern-desk.ops-jobs')
        <div data-ops-classic>
        <x-ui.page-header title="Jobs" description="Actions sent to devices" help="Dispatch actions to devices, watch their status and manage retries." icon="list-checks">
            <span class="ds-badge" data-tone="{{ $ops['kill_switch'] ? 'danger' : 'neutral' }}"><x-icon :name="$ops['kill_switch'] ? 'power' : 'circle-dashed'" :size="16" /><span>Kill switch: {{ $ops['kill_switch'] ? 'enabled' : 'disabled' }}</span></span>
            <span class="ds-badge" data-tone="neutral"><x-icon name="refresh-cw" :size="16" /><span>Retry: {{ $ops['max_retries'] }} attempts</span></span>
            <span class="ds-badge" data-tone="neutral"><x-icon name="clock" :size="16" /><span>Backoff: {{ $ops['base_backoff_seconds'] }}s</span></span>
            <x-ui.badge :tone="$healthLabel === 'stable' ? 'success' : ($healthLabel === 'watch' ? 'warning' : 'danger')" :label="'Health: '.$healthLabel" />
        </x-ui.page-header>
        </div>

        <div data-ops-classic>
        <x-ui.hero :tone="$ops['kill_switch'] ? 'danger' : ($failedJobs > 0 ? 'warning' : ($activeJobs > 0 ? 'accent' : 'success'))" :icon="$ops['kill_switch'] ? 'power' : ($failedJobs > 0 ? 'triangle-alert' : ($activeJobs > 0 ? 'clock' : 'circle-check'))"
            :title="$ops['kill_switch'] ? 'Job dispatch is paused' : ($failedJobs > 0 ? 'Some jobs failed' : ($activeJobs > 0 ? 'Jobs are in progress' : 'All jobs are in order'))"
            :text="$ops['kill_switch'] ? 'The kill switch is on, so no new job reaches a device. Turn it off in Operations Controls.' : ($failedJobs > 0 ? 'Open a failed job to see what went wrong, then re-run it.' : ($activeJobs > 0 ? 'Devices pick these up when they next check in.' : 'Nothing is waiting or failing right now.'))" data-jobs-summary>
        </x-ui.hero>
        </div>

        <section class="ds-stats" data-ops-classic>
            <x-ui.stat label="Jobs in View" :value="$totalJobs" hint="Jobs that match the status filter." icon="list-checks" />
            <x-ui.stat label="Active" :value="$activeJobs" hint="Pending + running + acked." icon="clock" />
            <x-ui.stat label="Completed" :value="$completedJobs" hint="Successfully finished jobs." icon="circle-check" />
            <x-ui.stat label="Failed" :value="$failedJobs" hint="Jobs whose runs failed and none is still waiting or running." icon="circle-x" :tone="$failedJobs > 0 ? 'danger' : null" />
            <x-ui.stat label="Script Hashes" :value="count($ops['allowed_script_hashes'])" hint="Allowlisted command hashes." icon="shield-check" />
        </section>

        <section class="grid gap-4 xl:grid-cols-3 jobs-reveal">
            <x-ui.card title="Queue New Job" description="Fill required fields, apply a quick template, then dispatch." icon="plus" data-ops-compose aria-hidden="false">
                <div class="mu-only ops-sheet-head"><strong>Dispatch a job</strong><button type="button" class="ops-btn ops-btn--sm" data-ops-compose-close><x-icon name="x" :size="14" /> <span>Close</span></button></div>
                <form method="POST" action="{{ route('admin.jobs.create') }}" class="space-y-3">
                    @csrf
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-xs font-medium text-slate-600">Job Type</label>
                            <select id="job-type-select" name="job_type" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                <option value="install_package" @selected(old('job_type', 'install_package') === 'install_package')>{{ \App\Support\Admin\JobTypeLabel::label('install_package') }}</option>
                                <option value="uninstall_package" @selected(old('job_type', 'install_package') === 'uninstall_package')>{{ \App\Support\Admin\JobTypeLabel::label('uninstall_package') }}</option>
                                <option value="install_msi" @selected(old('job_type', 'install_package') === 'install_msi')>{{ \App\Support\Admin\JobTypeLabel::label('install_msi') }}</option>
                                <option value="uninstall_msi" @selected(old('job_type', 'install_package') === 'uninstall_msi')>{{ \App\Support\Admin\JobTypeLabel::label('uninstall_msi') }}</option>
                                <option value="install_exe" @selected(old('job_type', 'install_package') === 'install_exe')>{{ \App\Support\Admin\JobTypeLabel::label('install_exe') }}</option>
                                <option value="install_custom" @selected(old('job_type', 'install_package') === 'install_custom')>{{ \App\Support\Admin\JobTypeLabel::label('install_custom') }}</option>
                                <option value="uninstall_exe" @selected(old('job_type', 'install_package') === 'uninstall_exe')>{{ \App\Support\Admin\JobTypeLabel::label('uninstall_exe') }}</option>
                                <option value="apply_policy" @selected(old('job_type', 'install_package') === 'apply_policy')>{{ \App\Support\Admin\JobTypeLabel::label('apply_policy') }}</option>
                                <option value="run_command" @selected(old('job_type', 'install_package') === 'run_command')>{{ \App\Support\Admin\JobTypeLabel::label('run_command') }}</option>
                                <option value="create_snapshot" @selected(old('job_type', 'install_package') === 'create_snapshot')>{{ \App\Support\Admin\JobTypeLabel::label('create_snapshot') }}</option>
                                <option value="restore_snapshot" @selected(old('job_type', 'install_package') === 'restore_snapshot')>{{ \App\Support\Admin\JobTypeLabel::label('restore_snapshot') }}</option>
                                <option value="update_agent" @selected(old('job_type', 'install_package') === 'update_agent')>{{ \App\Support\Admin\JobTypeLabel::label('update_agent') }}</option>
                                <option value="uninstall_agent" @selected(old('job_type', 'install_package') === 'uninstall_agent')>{{ \App\Support\Admin\JobTypeLabel::label('uninstall_agent') }}</option>
                                <option value="reconcile_software_inventory" @selected(old('job_type', 'install_package') === 'reconcile_software_inventory')>{{ \App\Support\Admin\JobTypeLabel::label('reconcile_software_inventory') }}</option>
                            </select>
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-slate-600">Target Type</label>
                            <select name="target_type" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                <option value="device" @selected(old('target_type') === 'device')>Device</option>
                                <option value="group" @selected(old('target_type') === 'group')>Group</option>
                            </select>
                        </div>
                    </div>

                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">Target</label>
                        <select name="target_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            <option value="" data-kind="all">Select target</option>
                            @foreach($devices as $device)
                                <option value="{{ $device->id }}" data-kind="device" @selected(old('target_id') === $device->id)>Device: {{ $device->hostname }}</option>
                            @endforeach
                            @foreach($groups as $group)
                                <option value="{{ $group->id }}" data-kind="group" @selected(old('target_id') === $group->id)>Group: {{ $group->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-xs font-medium text-slate-600">Priority</label>
                            <input name="priority" type="number" min="1" max="1000" value="{{ old('priority', 100) }}" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" />
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-slate-600">Stagger Seconds</label>
                            <input name="stagger_seconds" type="number" min="0" max="3600" value="{{ old('stagger_seconds', 0) }}" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" placeholder="0 = immediate" />
                        </div>
                    </div>

                    @if(session('warning'))
                        <div class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900" data-testid="run-command-policy-warning">{{ session('warning') }}</div>
                    @endif
                    <div id="run-command-options" class="space-y-3">
                        <p class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900" data-testid="run-command-policy-note">
                            <strong>Run command is off by default on agents.</strong> A device runs it only after a signed agent policy enables it (Agent security &gt; Agent policy), and only for allowlisted script hashes. Restart and shut down use dedicated power actions and do not need it.
                        </p>
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div>
                                <label class="mb-1 block text-xs font-medium text-slate-600">Run As (Run command)</label>
                                <select id="run-command-runas" name="run_as" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                    <option value="default" selected>default (agent context)</option>
                                    <option value="elevated">elevated (admin)</option>
                                    <option value="system">system</option>
                                </select>
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-medium text-slate-600">Timeout Seconds (Run command)</label>
                                <input id="run-command-timeout" name="timeout_seconds" type="number" min="30" max="3600" value="300" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" />
                            </div>
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-slate-600">Reason (Run command)</label>
                            <input name="approval_reason" maxlength="1000" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" placeholder="Why this command must run on these devices" data-testid="run-command-reason" />
                            <p class="mt-1 text-xs text-slate-500">A command job runs as SYSTEM. Writing one needs the Run privileged policy actions permission, and you confirm with your own password; it is then queued at once.</p>
                        </div>
                        <x-ui.confirm-password />
                    </div>
                    <div id="agent-job-password" class="hidden space-y-1">
                        <p class="text-xs text-slate-500">Removing or replacing the agent needs your password, as on the device page.</p>
                        <x-ui.confirm-password />
                    </div>

                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">Payload JSON</label>
                        <textarea id="payload-json-input" name="payload_json" translate="no" data-keep="{{ old('payload_json') !== null ? '1' : '0' }}" placeholder='{"winget_id":"Vendor.App"}' class="w-full min-h-40 rounded-lg border border-slate-300 px-3 py-2 font-mono text-xs" required>{{ old('payload_json') }}</textarea>
                    </div>

                    <div class="rounded-lg border border-slate-200 bg-slate-50 p-2">
                        <p class="mb-1 text-[11px] font-semibold uppercase tracking-wide text-slate-600">Quick Templates</p>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" data-template-job="run_command" class="job-template rounded border border-slate-300 bg-white px-2 py-1 text-[11px]">{{ \App\Support\Admin\JobTypeLabel::label('run_command') }}</button>
                            <button type="button" data-template-job="create_snapshot" class="job-template rounded border border-slate-300 bg-white px-2 py-1 text-[11px]">{{ \App\Support\Admin\JobTypeLabel::label('create_snapshot') }}</button>
                            <button type="button" data-template-job="restore_snapshot" class="job-template rounded border border-slate-300 bg-white px-2 py-1 text-[11px]">{{ \App\Support\Admin\JobTypeLabel::label('restore_snapshot') }}</button>
                            <button type="button" data-template-job="update_agent" class="job-template rounded border border-slate-300 bg-white px-2 py-1 text-[11px]">{{ \App\Support\Admin\JobTypeLabel::label('update_agent') }}</button>
                            <button type="button" data-template-job="uninstall_agent" class="job-template rounded border border-slate-300 bg-white px-2 py-1 text-[11px]">{{ \App\Support\Admin\JobTypeLabel::label('uninstall_agent') }}</button>
                            <button type="button" data-template-job="install_custom" class="job-template rounded border border-slate-300 bg-white px-2 py-1 text-[11px]">{{ \App\Support\Admin\JobTypeLabel::label('install_custom') }}</button>
                            <button type="button" data-template-job="uninstall_exe" class="job-template rounded border border-slate-300 bg-white px-2 py-1 text-[11px]">{{ \App\Support\Admin\JobTypeLabel::label('uninstall_exe') }}</button>
                            <button type="button" data-template-job="reconcile_software_inventory" class="job-template rounded border border-slate-300 bg-white px-2 py-1 text-[11px]">{{ \App\Support\Admin\JobTypeLabel::label('reconcile_software_inventory') }}</button>
                        </div>
                    </div>

                    <p id="job-type-help" class="text-xs text-slate-500">Choose a template to auto-fill payload for the selected job type.</p>
                    <x-ui.button variant="primary" type="submit" icon="rocket">Queue Job</x-ui.button>
                </form>
            </x-ui.card>

            <x-ui.card title="Jobs Timeline" description="Monitor statuses, inspect details, and rerun jobs quickly." icon="list-checks" class="xl:col-span-2" data-ops-classic>
                <x-slot:actions>
                        <form method="POST" action="{{ route('admin.jobs.store-clear') }}" onsubmit="return confirm('Store snapshot and clear completed jobs?');">
                            @csrf
                            <input type="hidden" name="scope" value="completed">
                            <input type="hidden" name="store_snapshot" value="1">
                            <x-ui.button type="submit" size="sm" icon="history">Archive and clear completed</x-ui.button>
                        </form>
                        <form method="POST" action="{{ route('admin.jobs.store-clear') }}" onsubmit="return confirm('Store snapshot and clear ALL jobs? This cannot be undone in UI.');">
                            @csrf
                            <input type="hidden" name="scope" value="all">
                            <input type="hidden" name="store_snapshot" value="1">
                            <x-ui.button variant="danger" type="submit" size="sm" icon="trash-2">Archive and clear all</x-ui.button>
                        </form>
                </x-slot:actions>

                <div class="mb-3 grid gap-2 sm:grid-cols-3">
                    <input id="jobs-quick-search" type="text" placeholder="Quick filter by type/target/status" class="ds-input sm:col-span-2" />
                    <select id="jobs-status-filter" name="status" class="ds-input">
                        <option value="">All statuses</option>
                        @foreach (['pending', 'acked', 'running', 'completed', 'failed', 'non_compliant', 'cancelled', 'awaiting_approval'] as $option)
                            <option value="{{ $option }}" @selected(($status_filter ?? '') === $option)>{{ \App\Support\Admin\JobTypeLabel::statusLabel($option) }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="ds-table-wrap">
                    <table class="ds-table">
                        <thead>
                            <tr>
                                <th class="px-3 py-2">Job</th>
                                <th class="px-3 py-2">Type</th>
                                <th class="px-3 py-2">Target</th>
                                <th class="px-3 py-2">Status</th>
                                <th class="px-3 py-2">Priority</th>
                                <th class="px-3 py-2">Created</th>
                                <th class="px-3 py-2">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="jobs-table-body">
                            @foreach($jobs as $job)
                                @php
                                    $status = strtolower((string) $job->status);
                                    $statusTone = match ($status) {
                                        'success', 'completed' => 'success',
                                        'failed', 'non_compliant', 'error' => 'danger',
                                        'running', 'acked' => 'info',
                                        'queued', 'pending', 'awaiting_approval' => 'warning',
                                        default => 'neutral',
                                    };
                                    $statusIcon = match ($status) {
                                        'running' => 'refresh-cw',
                                        'acked' => 'check',
                                        'queued', 'pending', 'awaiting_approval' => 'clock',
                                        'cancelled', 'canceled', 'expired' => 'ban',
                                        default => null,
                                    };
                                    $targetId = (string) ($job->target_id ?? '');
                                    $targetType = strtolower((string) ($job->target_type ?? ''));
                                    $resolvedTargetName = match ($targetType) {
                                        'device' => (string) ($deviceNameMap->get($targetId, '')),
                                        'group' => (string) ($groupNameMap->get($targetId, '')),
                                        default => '',
                                    };
                                @endphp
                                <tr
                                    class="border-t border-slate-200 jobs-row"
                                    data-filter="{{ strtolower($job->job_type.' '.\App\Support\Admin\JobTypeLabel::label($job->job_type).' '.$job->target_type.' '.$job->target_id.' '.$job->status.' '.$job->id) }}"
                                    data-status="{{ $status }}"
                                >
                                    <td class="px-3 py-2 align-top">
                                        <p class="jobs-mono text-xs text-slate-700">{{ $job->id }}</p>
                                    </td>
                                    <td class="px-3 py-2 align-top">
                                        <p class="font-medium text-slate-800">{{ \App\Support\Admin\JobTypeLabel::label($job->job_type) }}</p>
                                    </td>
                                    <td class="px-3 py-2 align-top">
                                        <p class="text-slate-700">{{ \App\Support\Admin\JobTypeLabel::targetTypeLabel($job->target_type) }}</p>
                                        @if($resolvedTargetName !== '')
                                            <p class="text-xs font-semibold text-slate-800">{{ $resolvedTargetName }}</p>
                                        @endif
                                        <p class="jobs-mono text-xs text-slate-500" translate="no">{{ $job->target_id }}</p>
                                    </td>
                                    <td class="px-3 py-2 align-top">
                                        <x-ui.badge :tone="$statusTone" :icon="$statusIcon" :label="\App\Support\Admin\JobTypeLabel::statusLabel($job->status)" />
                                        @if(($job->skipped_runs ?? 0) > 0)
                                            <p class="mt-1"><x-ui.badge tone="success" icon="check" :label="'Skipped installed: '.$job->skipped_runs" /></p>
                                        @endif
                                    </td>
                                    <td class="px-3 py-2 align-top jobs-mono text-slate-700">{{ $job->priority }}</td>
                                    <td class="px-3 py-2 align-top text-slate-600">{{ $job->created_at?->isoFormat('YYYY-MM-DD HH:mm') }}</td>
                                    <td class="px-3 py-2 align-top">
                                        <div class="flex flex-wrap items-center gap-1">
                                            <x-ui.button size="sm" icon="eye" :href="route('admin.jobs.show', $job->id)">Details</x-ui.button>
                                            @unless(\App\Services\Protection\ProtectionActionCatalog::isProtectionJobType($job->job_type))
                                            <form method="POST" action="{{ route('admin.jobs.rerun', $job->id) }}" onsubmit="return confirm('Re-run this job with the same payload and target?');">
                                                @csrf
                                                <x-ui.button type="submit" size="sm" icon="refresh-cw">Re-run</x-ui.button>
                                            </form>
                                            @endunless
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if($jobs->total() === 0)
                    <x-ui.empty icon="list-checks" :title="($status_filter ?? '') !== '' ? 'No jobs match this filter.' : 'No jobs have been queued yet.'" text="Fill in the form to send an action to a device or a group.">
                        @if(($status_filter ?? '') !== '')<x-ui.button icon="x" :href="route('admin.jobs')">Show all statuses</x-ui.button>@endif
                    </x-ui.empty>
                @endif
                <div id="jobs-empty-filter" class="mt-3 hidden rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-500">
                    No jobs match your quick filter.
                </div>
                <div class="mt-4">{{ $jobs->links() }}</div>
            </x-ui.card>
        </section>

        <x-ui.card title="Runtime Policy Snapshot" icon="shield-check" class="jobs-reveal" data-ops-classic>
            <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-4">
                <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">
                    <p class="jobs-kv">Kill Switch</p>
                    <p class="mt-1 text-sm font-medium text-slate-800">{{ $ops['kill_switch'] ? 'Enabled (dispatch paused)' : 'Disabled' }}</p>
                </div>
                <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">
                    <p class="jobs-kv">Retry Policy</p>
                    <p class="mt-1 text-sm font-medium text-slate-800">max {{ $ops['max_retries'] }} attempts</p>
                </div>
                <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">
                    <p class="jobs-kv">Backoff</p>
                    <p class="mt-1 text-sm font-medium text-slate-800">{{ $ops['base_backoff_seconds'] }} seconds</p>
                </div>
                <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">
                    <p class="jobs-kv">Allowed Hashes</p>
                    <p class="mt-1 text-sm font-medium text-slate-800">{{ count($ops['allowed_script_hashes']) }}</p>
                </div>
            </div>
            <p class="mt-2 text-xs text-slate-500">Change these in Overview > Operations Controls.</p>
        </x-ui.card>
    </div>

    <script>
        (function () {
            const type = document.querySelector('select[name="target_type"]');
            const target = document.querySelector('select[name="target_id"]');
            const jobType = document.getElementById('job-type-select');
            const payload = document.getElementById('payload-json-input');
            const help = document.getElementById('job-type-help');
            const templateButtons = Array.from(document.querySelectorAll('.job-template'));
            const runCommandOptions = document.getElementById('run-command-options');
            const runCommandRunAs = document.getElementById('run-command-runas');
            const runCommandTimeout = document.getElementById('run-command-timeout');
            const quickSearch = document.getElementById('jobs-quick-search');
            const statusFilter = document.getElementById('jobs-status-filter');
            const rows = Array.from(document.querySelectorAll('.jobs-row'));
            const emptyNotice = document.getElementById('jobs-empty-filter');

            if (!type || !target) return;

            const options = Array.from(target.options);
            const templates = {
                install_package: {"winget_id":"Vendor.App"},
                uninstall_package: {"winget_id":"Vendor.App"},
                install_msi: {"download_url":"https://example.local/app.msi","sha256":"<64-hex>","file_name":"app.msi","msi_args":"/qn /norestart"},
                uninstall_msi: {"product_code":"{00000000-0000-0000-0000-000000000000}"},
                install_exe: {"download_url":"https://example.local/app.exe","sha256":"<64-hex>","file_name":"app.exe","silent_args":"/S"},
                run_command: {"script":"Get-ComputerInfo | Select-Object WindowsProductName,OsVersion"},
                create_snapshot: {"provider":"windows_restore_point","label":"Lab-Before-Change","restore_point_type":"MODIFY_SETTINGS","include_vss":false,"vss_volumes":["C:"],"fail_on_vss_error":false},
                restore_snapshot: {"provider":"windows_restore_point","restore_point_description":"Lab-Before-Change","reboot_now":true,"reboot_command":"shutdown.exe /r /t 0"},
                update_agent: {"download_url":"https://example.local/agent.zip","sha256":"<64-hex>","file_name":"dms-agent.zip","rollback_command":"sc start DmsAgent"},
                uninstall_agent: {"service_name":"DMSAgent","install_dir":"C:\\Program Files\\DMS Agent","data_dir":"C:\\ProgramData\\DMS","admin_confirmed":true,"admin_confirmed_at":"2026-02-26T00:00:00Z","admin_confirmation_ttl_minutes":30,"admin_confirmation_nonce":"<uuid>"},
                install_custom: {"download_url":"https://example.local/app.exe","sha256":"<64-hex>","file_name":"app.exe","silent_args":"/S","rollback_command":"\"C:\\Program Files\\Vendor\\App\\uninstall.exe\" /S"},
                uninstall_exe: {"command":"\"C:\\Program Files\\Vendor\\App\\uninstall.exe\" /S"},
                apply_policy: {"rules":[{"type":"registry","config":{"path":"HKLM\\SOFTWARE\\Vendor\\App","name":"Setting","type":"DWORD","value":1},"enforce":true}]},
                reconcile_software_inventory: {"sources":["registry_uninstall","winget_list","dpkg_list","rpm_list"]}
            };
            const defaultHelp = help ? help.textContent : '';
            const helps = {
                run_command: 'run_command executes payload.script directly; allowlist and policy checks apply on agent.',
                create_snapshot: 'create_snapshot creates a Windows restore point and can optionally include VSS shadows.',
                restore_snapshot: 'restore_snapshot restores from sequence/description and may reboot immediately.',
                update_agent: 'update_agent accepts rollback_command when upgrade verification fails.',
                uninstall_agent: 'uninstall_agent may require tamper-protection confirmation fields.',
                install_custom: 'install_custom supports EXE/custom installer with silent args.',
                uninstall_exe: 'uninstall_exe executes the uninstall command via endpoint shell.',
                apply_policy: 'apply_policy sends the rules of the payload straight to the devices. Prefer assigning a policy version.',
                reconcile_software_inventory: 'Collects software inventory and writes back endpoint software state.'
            };

            function syncTargets() {
                const typeValue = type.value;
                options.forEach(function (opt) {
                    const kind = opt.getAttribute('data-kind') || '';
                    const visible = kind === 'all' || kind === typeValue;
                    opt.hidden = !visible;
                });
                const selected = target.selectedOptions[0];
                if (!selected || selected.hidden || selected.value === '') {
                    const firstVisible = options.find(function (o) { return !o.hidden && o.value !== ''; });
                    target.value = firstVisible ? firstVisible.value : '';
                }
            }

            // The example follows the selected type until the admin types in the box.
            let payloadEdited = payload ? payload.getAttribute('data-keep') === '1' : false;
            if (payload) payload.addEventListener('input', function () { payloadEdited = true; });

            function setTemplate(job, keepTyped) {
                if (!payload) return;
                if (templates[job]) {
                    // The gray hint always shows the example of the selected type.
                    payload.placeholder = JSON.stringify(templates[job]);
                }
                if (templates[job] && !keepTyped) {
                    payload.value = JSON.stringify(templates[job], null, 2);
                    payloadEdited = false;
                }
                if (help && helps[job]) {
                    help.textContent = helps[job];
                }
            }

            function syncRunCommandOptions() {
                if (!jobType || !runCommandOptions) return;
                const isRunCommand = jobType.value === 'run_command';
                runCommandOptions.classList.toggle('hidden', !isRunCommand);
                runCommandOptions.querySelectorAll('input[name=confirm_password]').forEach((el) => { el.disabled = !isRunCommand; });
                const agentPassword = document.getElementById('agent-job-password');
                if (agentPassword) {
                    const isAgentJob = jobType.value === 'uninstall_agent' || jobType.value === 'update_agent';
                    agentPassword.classList.toggle('hidden', !isAgentJob);
                    agentPassword.querySelectorAll('input[name=confirm_password]').forEach((el) => { el.disabled = !isAgentJob; });
                }
                if (!isRunCommand) return;
                if (runCommandRunAs && !runCommandRunAs.value) runCommandRunAs.value = 'default';
                if (runCommandTimeout && !runCommandTimeout.value) runCommandTimeout.value = '300';
            }

            function applyJobsFilter() {
                if (!quickSearch || rows.length === 0) return;
                const q = quickSearch.value.trim().toLowerCase();
                let visibleCount = 0;

                rows.forEach(function (row) {
                    const text = row.getAttribute('data-filter') || '';
                    const show = q === '' || text.includes(q);
                    row.classList.toggle('hidden', !show);
                    if (show) visibleCount++;
                });

                if (emptyNotice) {
                    emptyNotice.classList.toggle('hidden', visibleCount !== 0);
                }
            }

            type.addEventListener('change', syncTargets);
            if (jobType) {
                jobType.addEventListener('change', function () {
                    const selected = jobType.value;
                    if (help) {
                        help.textContent = helps[selected] || defaultHelp;
                    }
                    // The example follows the type unless the admin typed in the box; the gray hint always follows the type.
                    setTemplate(selected, payloadEdited);
                    syncRunCommandOptions();
                });
            }
            templateButtons.forEach(function (btn) {
                btn.addEventListener('click', function () {
                    const job = btn.getAttribute('data-template-job') || '';
                    if (jobType && job !== '') {
                        jobType.value = job;
                    }
                    setTemplate(job);
                    syncRunCommandOptions();
                });
            });
            if (quickSearch) quickSearch.addEventListener('input', applyJobsFilter);
            // The status filter reloads the list from the server (all pages, not only this one).
            if (statusFilter) statusFilter.addEventListener('change', function () {
                const url = new URL(window.location.href);
                if (statusFilter.value) { url.searchParams.set('status', statusFilter.value); } else { url.searchParams.delete('status'); }
                url.searchParams.delete('page');
                window.location.assign(url.toString());
            });

            syncTargets();
            if (jobType) {
                // After a validation error the form keeps what was typed: the payload is not replaced by the sample.
                setTemplate(jobType.value, payload && payload.getAttribute('data-keep') === '1');
                syncRunCommandOptions();
            }
            applyJobsFilter();
        })();
    </script>
</x-admin-layout>
