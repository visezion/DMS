<x-admin-layout title="Group Detail" heading="Group Detail">
    @php
        $members = $members ?? collect();
        $policies = $policies ?? collect();
        $packages = $packages ?? collect();
        $availableDevices = collect($availableDevices ?? []);
        // An option holds plain text only, so its status word is translated here and the whole option is marked as data.
        $trWord = fn (string $word): string => app(\App\Support\UiTextLocalizer::class)->translatePlain($word, app()->getLocale())['text'];
    @endphp
    <style>
        .group-detail-shell {
            --gd-border: #d7deea;
            --gd-border-strong: #cbd5e1;
            --gd-panel-bg: #ffffff;
            --gd-panel-muted: #f8fafc;
            --gd-hero-start: #f8fbff;
            --gd-hero-mid: #ffffff;
            --gd-hero-end: #e8f0fb;
            --gd-subtle-text: #64748b;
            --gd-shadow: 0 18px 40px rgba(15, 23, 42, 0.07);
        }

        html[data-theme="dark"] .group-detail-shell {
            --gd-border: #334155;
            --gd-border-strong: #475569;
            --gd-panel-bg: #0f172a;
            --gd-panel-muted: #111c2d;
            --gd-hero-start: #111827;
            --gd-hero-mid: #0f172a;
            --gd-hero-end: #172554;
            --gd-subtle-text: #94a3b8;
            --gd-shadow: 0 24px 60px rgba(2, 6, 23, 0.4);
        }

        .group-detail-shell .group-detail-panel {
            border-color: var(--gd-border) !important;
            background: var(--gd-panel-bg) !important;
            box-shadow: var(--gd-shadow);
        }

        .group-detail-shell .group-detail-panel--hero {
            background: linear-gradient(135deg, var(--gd-hero-start), var(--gd-hero-mid) 48%, var(--gd-hero-end)) !important;
        }

        .group-detail-shell .group-detail-subpanel,
        .group-detail-shell .group-detail-list-card,
        .group-detail-shell .group-detail-metric,
        .group-detail-shell .group-detail-search,
        .group-detail-shell .group-detail-chip {
            border-color: var(--gd-border) !important;
            background: var(--gd-panel-muted) !important;
        }

        .group-detail-shell .group-detail-empty {
            color: var(--gd-subtle-text) !important;
        }

        html[data-theme="dark"] .group-detail-shell .border-emerald-200 {
            border-color: rgba(52, 211, 153, 0.36) !important;
        }

        html[data-theme="dark"] .group-detail-shell [class*="bg-emerald-50"] {
            background-color: rgba(6, 95, 70, 0.24) !important;
        }

        html[data-theme="dark"] .group-detail-shell [class*="bg-red-50"],
        html[data-theme="dark"] .group-detail-shell .bg-red-100 {
            background-color: rgba(127, 29, 29, 0.24) !important;
        }

        html[data-theme="dark"] .group-detail-shell .border-red-300 {
            border-color: rgba(248, 113, 113, 0.35) !important;
        }
    </style>
    <div class="group-detail-shell space-y-4">
<x-ui.page-header :title="$group->name" description="Device group" :help="($group->description ?: 'No description').'. Last update: '.$group->updated_at.'. Manage the members, policies and packages of this group below.'" icon="users">
        <x-ui.button variant="ghost" icon="arrow-left" :href="route('admin.groups')">Back to Groups</x-ui.button>
        <form method="POST" action="{{ route('admin.groups.delete', $group->id) }}" onsubmit="return confirm('Delete this group? Members will be detached and cleanup jobs will be queued.');">
            @csrf
            @method('DELETE')
            <x-ui.button variant="danger" icon="trash-2" type="submit">Delete Group</x-ui.button>
        </form>
    </x-ui.page-header>

    <section class="ds-stats" aria-label="Group summary">
        <x-ui.stat label="Members" :value="$members->count()" icon="monitor" />
        <x-ui.stat label="Policies" :value="$policies->count()" icon="scroll-text" />
        <x-ui.stat label="Packages" :value="$packages->count()" icon="package" />
    </section>

    <section class="group-detail-panel rounded-2xl border border-slate-200 bg-white p-4 mb-4 group-shell">
        <div class="flex flex-wrap items-start justify-between gap-3 mb-3">
            <div>
                <h2 class="font-semibold text-slate-900 flex items-center gap-2">
                    <svg class="h-4 w-4 text-slate-700" viewBox="0 0 24 24" fill="currentColor"><path d="M12 2 4 6v6c0 5 3.5 7.8 8 9 4.5-1.2 8-4 8-9V6l-8-4Z"/><path d="m9.5 12 1.8 1.8L14.8 10" fill="none" stroke="currentColor" stroke-width="1.8"/></svg>
                    Kiosk Lockdown Bundle
                </h2>
                <p class="text-xs text-slate-500 mt-1">Applies composable lockdown controls to this group using your existing policy engine.</p>
            </div>
            <div class="group-detail-subpanel rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-600">
                Target: <span class="font-semibold text-slate-800" translate="no">{{ $group->name }}</span>
            </div>
        </div>

        <form method="POST" action="{{ route('admin.groups.kiosk-lockdown', $group->id) }}" class="space-y-3">
            @csrf
            @error('group_policy')
                <div class="rounded border border-red-300 bg-red-50 px-3 py-2 text-xs text-red-700">{{ $message }}</div>
            @enderror
            <div class="grid gap-2 md:grid-cols-2 xl:grid-cols-3">
                @foreach(($kioskPresetMatrix ?? []) as $section)
                    @php
                        $toggle = (string) ($section['toggle'] ?? '');
                        $presetKeys = collect($section['preset_keys'] ?? [])->filter()->values();
                        $allAssigned = false;
                        if ($presetKeys->count() > 0) {
                            $allAssigned = true;
                            foreach ($presetKeys as $presetKey) {
                                if (!((bool) (($assignedKioskPresetMap ?? [])[$presetKey] ?? false))) {
                                    $allAssigned = false;
                                    break;
                                }
                            }
                        }
                        if ($toggle === '') {
                            continue;
                        }
                    @endphp
                    <label class="group-detail-subpanel rounded-xl border px-3 py-2 {{ $allAssigned ? 'border-emerald-200 bg-emerald-50/70' : 'border-slate-200 bg-slate-50/70' }}">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-sm font-medium text-slate-900">{{ $section['label'] ?? $toggle }}</span>
                            <span class="text-[11px] {{ $allAssigned ? 'text-emerald-700' : 'text-slate-500' }}">{{ $allAssigned ? 'assigned' : 'not fully assigned' }}</span>
                        </div>
                        <div class="mt-2 flex items-center gap-2 text-xs text-slate-600">
                            <input type="checkbox" name="{{ $toggle }}" value="1" checked class="rounded border-slate-300">
                            Include in rollout
                        </div>
                    </label>
                @endforeach
            </div>

            <label class="flex items-center gap-2 text-xs text-slate-700">
                <input type="checkbox" name="queue_now" value="1" checked class="rounded border-slate-300">
                Queue policy jobs to current group members now
            </label>

            <button class="rounded-lg bg-skyline text-white px-4 py-2 text-sm">Apply Kiosk Lockdown Bundle</button>
        </form>
    </section>

    @php
        $isDynamic = \App\Services\Groups\DynamicDeviceGroups::isDynamic($group);
        $ruleRows = $isDynamic ? $group->dynamic_rule['conditions'] : [];
        $ruleRows = array_pad($ruleRows, max(3, count($ruleRows) + 1), ['attribute' => '', 'op' => 'equals', 'value' => '']);
        $ruleOps = ['equals' => 'equals', 'not_equals' => 'not equals', 'starts_with' => 'starts with', 'contains' => 'contains', 'in' => 'is one of', 'within' => 'is in or below (OU)'];
        $ruleAttrs = ['ou' => 'OU of the computer', 'hostname' => 'host name', 'os' => 'operating system', 'os_version' => 'OS version', 'agent_version' => 'agent version'];
    @endphp
    <section class="group-detail-panel rounded-2xl border border-slate-200 bg-white p-4 mb-4" data-group-membership="{{ $isDynamic ? 'dynamic' : 'static' }}">
        <h2 class="font-semibold text-slate-900 mb-1">Membership</h2>
        <p class="text-xs text-slate-600 mb-3">Static: you add PCs by hand. Dynamic: PCs join and leave by a rule, for example every PC whose computer account is in an OU, so the policies and packages of this group reach new PCs of that OU by themselves. The OU comes from the directory sync (the computer linked to the PC).</p>
        @if (auth()->user()?->hasPermission('groups.write'))
            <form method="POST" action="{{ route('admin.groups.dynamic.save', $group->id) }}" class="space-y-2">
                @csrf
                <div class="flex flex-wrap items-center gap-3 text-sm">
                    <label class="flex items-center gap-1"><input type="radio" name="mode" value="static" @checked(! $isDynamic)> <span>Static</span></label>
                    <label class="flex items-center gap-1"><input type="radio" name="mode" value="dynamic" @checked($isDynamic)> <span>Dynamic: when</span></label>
                    <select name="match" class="rounded border border-slate-300 px-2 py-1 text-sm">
                        <option value="all" @selected(($group->dynamic_rule['match'] ?? 'all') === 'all')>all of these are true</option>
                        <option value="any" @selected(($group->dynamic_rule['match'] ?? 'all') === 'any')>any of these is true</option>
                    </select>
                </div>
                @foreach ($ruleRows as $row)
                    <div class="flex flex-wrap gap-2">
                        <select name="rule_attribute[]" class="rounded border border-slate-300 px-2 py-1 text-sm"><option value=""></option>@foreach ($ruleAttrs as $k => $label)<option value="{{ $k }}" @selected($row['attribute'] === $k)>{{ $label }}</option>@endforeach</select>
                        <select name="rule_op[]" class="rounded border border-slate-300 px-2 py-1 text-sm">@foreach ($ruleOps as $k => $label)<option value="{{ $k }}" @selected($row['op'] === $k)>{{ $label }}</option>@endforeach</select>
                        <input name="rule_value[]" value="{{ $row['value'] }}" maxlength="500" list="group-ou-paths" class="rounded border border-slate-300 px-2 py-1 text-sm">
                    </div>
                @endforeach
                <datalist id="group-ou-paths">@foreach ($ouPaths as $path)<option value="{{ $path }}">@endforeach</datalist>
                <button class="rounded bg-skyline text-white px-3 py-1.5 text-xs">Save membership</button>
            </form>
            @if ($isDynamic)
                <div class="mt-3 flex flex-wrap items-end gap-2">
                    <form method="POST" action="{{ route('admin.groups.dynamic.sync', $group->id) }}">@csrf<button class="rounded border border-slate-300 px-3 py-1.5 text-xs">Update members now</button></form>
                    <details class="text-xs">
                        <summary class="cursor-pointer">Update past the safety limit</summary>
                        <form method="POST" action="{{ route('admin.groups.dynamic.sync', $group->id) }}" class="mt-2 flex flex-wrap items-end gap-2">
                            @csrf
                            <input type="hidden" name="force" value="1">
                            <input name="confirm" required maxlength="10" placeholder="Type SYNC" class="rounded border border-slate-300 px-2 py-1 text-xs">
                            <button class="rounded border border-red-300 text-red-700 px-3 py-1.5 text-xs">Update anyway</button>
                        </form>
                    </details>
                </div>
            @endif
        @endif
    </section>

    <div class="grid gap-4 xl:grid-cols-3">
        <section class="group-detail-panel rounded-2xl border border-slate-200 bg-white p-4 group-shell">
            <h2 class="font-semibold text-slate-900 mb-3 flex items-center gap-2">
                <svg class="h-4 w-4 text-slate-700" viewBox="0 0 24 24" fill="currentColor"><path d="M16 11a3 3 0 1 0 0-6 3 3 0 0 0 0 6ZM8 12a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7Zm-5.5 8a5.5 5.5 0 0 1 11 0h-11ZM13 20a5 5 0 0 1 8.5-3.5V20H13Z"/></svg>
                Group Members
            </h2>
            @if ($isDynamic)<p class="text-xs text-slate-600 mb-3" data-dynamic-members-note>The members follow the rule above; they are updated every 15 minutes and after each directory sync.</p>@else
            <form method="POST" action="{{ route('admin.groups.members.add', $group->id) }}" class="searchable-select-form search-panel-shell group-detail-search rounded-xl space-y-2 mb-3" data-empty-label="No devices match this search." data-placeholder-label="Add device..." data-count-label="available">
                @csrf
                <div class="flex items-center justify-between gap-2">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-500">Add Member</p>
                        <p class="text-[11px] text-slate-500">Search by hostname, then add the selected device to this group.</p>
                    </div>
                    <span class="group-detail-chip rounded-full border border-slate-200 bg-white px-2 py-1 text-[11px] text-slate-600 searchable-select-count">
                        {{ $availableDevices->count() }} available
                    </span>
                </div>
                <div class="grid gap-2">
                    <input
                        type="search"
                        class="searchable-select-input rounded border border-slate-300 px-3 py-2 text-sm"
                        placeholder="Search devices by hostname..."
                        autocomplete="off"
                    />
                    <div class="flex gap-2">
                        <select name="device_id" class="searchable-select-control flex-1 rounded border border-slate-300 px-2 py-1.5 text-sm" required>
                            <option value="">Add device...</option>
                            @foreach($availableDevices as $device)
                                <option value="{{ $device->id }}" translate="no">{{ $device->hostname }}</option>
                            @endforeach
                        </select>
                        <button class="rounded bg-ink text-white px-3 py-1.5 text-xs">Add</button>
                    </div>
                    <p class="text-[11px] text-slate-500 searchable-select-empty hidden">No devices match this search.</p>
                </div>
            </form>
            @endif

            <div class="max-h-80 overflow-auto space-y-2 pr-1">
                @forelse($members as $member)
                    <div class="group-detail-list-card flex items-center justify-between rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-slate-900 truncate" translate="no">{{ $member->hostname }}</p>
                            <p class="text-[11px] text-slate-500"><span>status:</span> <span>{{ $member->status }}</span> | <span>agent:</span> <span translate="no">{{ $member->agent_version }}</span></p>
                        </div>
                        @unless ($isDynamic)
                        <form method="POST" action="{{ route('admin.groups.members.remove', [$group->id, $member->device_id]) }}">
                            @csrf
                            @method('DELETE')
                            <button class="rounded border border-red-300 text-red-700 px-2 py-1 text-xs">Remove</button>
                        </form>
                        @endunless
                    </div>
                @empty
                    <p class="group-detail-empty text-xs text-slate-500">No members yet.</p>
                @endforelse
            </div>
        </section>

        <section class="group-detail-panel rounded-2xl border border-slate-200 bg-white p-4 group-shell">
            <h2 class="font-semibold text-slate-900 mb-3 flex items-center gap-2">
                <svg class="h-4 w-4 text-slate-700" viewBox="0 0 24 24" fill="currentColor"><path d="M12 3 4 7v6c0 5 3.5 7.8 8 9 4.5-1.2 8-4 8-9V7l-8-4Z"/></svg>
                Group Policies
            </h2>
            <form method="POST" action="{{ route('admin.groups.policies.add', $group->id) }}" class="searchable-select-form search-panel-shell group-detail-search rounded-xl space-y-2 mb-3" data-empty-label="No policies match this search." data-placeholder-label="Assign policy version..." data-count-label="versions">
                @csrf
                <div class="flex items-center justify-between gap-2">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-500">Assign Policy</p>
                        <p class="text-[11px] text-slate-500">Search by policy name, slug, version, or status before adding it to this group.</p>
                    </div>
                    <span class="group-detail-chip rounded-full border border-slate-200 bg-white px-2 py-1 text-[11px] text-slate-600 searchable-select-count">
                        {{ collect($policyVersionOptions ?? [])->count() }} versions
                    </span>
                </div>
                <div class="grid gap-2">
                    <input
                        type="search"
                        class="searchable-select-input rounded border border-slate-300 px-3 py-2 text-sm"
                        placeholder="Search policy versions..."
                        autocomplete="off"
                    />
                    <select name="policy_version_id" class="searchable-select-control w-full rounded border border-slate-300 px-2 py-1.5 text-sm" required>
                        <option value="">Assign policy version...</option>
                        @foreach(($policyVersionOptions ?? collect()) as $option)
                            <option value="{{ $option->id }}" translate="no">{{ $option->policy_name }} ({{ $option->policy_slug }}) v{{ $option->version_number }} [{{ $trWord((string) $option->status) }}]</option>
                        @endforeach
                    </select>
                    <p class="text-[11px] text-slate-500 searchable-select-empty hidden">No policies match this search.</p>
                </div>
                <label class="flex items-center gap-2 text-xs text-slate-700">
                    <input type="checkbox" name="queue_now" value="1" checked>
                    Queue apply policy now
                </label>
                <label class="flex items-center gap-2 text-xs text-slate-700" title="A privileged policy (runs commands as SYSTEM) is limited in how many devices it reaches unless you confirm.">
                    <input type="checkbox" name="confirm_wide_scope" value="1">
                    Confirm wide scope for a privileged policy
                </label>
                <button class="rounded bg-skyline text-white px-3 py-1.5 text-xs">Add Policy</button>
            </form>
            <div class="max-h-80 overflow-auto space-y-2 pr-1">
                @forelse($policies as $policy)
                    <div class="group-detail-list-card rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-slate-900 truncate" translate="no">{{ $policy->policy_name }}</p>
                            <p class="text-[11px] text-slate-500 font-mono truncate">{{ $policy->policy_slug }}</p>
                            <p class="text-[11px] text-slate-500"><span>version:</span> {{ $policy->version_number }} | <span>status:</span> <span translate="no">{{ $trWord((string) $policy->policy_version_status) }}</span></p>
                        </div>
                        <form method="POST" action="{{ route('admin.groups.policies.remove', [$group->id, $policy->assignment_id]) }}">
                            @csrf
                            @method('DELETE')
                            <button class="rounded border border-red-300 text-red-700 px-2 py-1 text-xs">Remove</button>
                        </form>
                    </div>
                @empty
                    <p class="group-detail-empty text-xs text-slate-500">No policy assignments for this group.</p>
                @endforelse
            </div>
        </section>

        <section class="group-detail-panel rounded-2xl border border-slate-200 bg-white p-4 group-shell">
            <h2 class="font-semibold text-slate-900 mb-3 flex items-center gap-2">
                <svg class="h-4 w-4 text-slate-700" viewBox="0 0 24 24" fill="currentColor"><path d="M12 3 4 7l8 4 8-4-8-4Z"/><path d="M4 7v10l8 4 8-4V7"/></svg>
                Group Packages
            </h2>
            @error('group_package')
                <div class="mb-2 rounded border border-red-300 bg-red-50 px-2 py-1 text-xs text-red-700">{{ $message }}</div>
            @enderror
            <form method="POST" action="{{ route('admin.groups.packages.add', $group->id) }}" class="searchable-select-form search-panel-shell group-detail-search rounded-xl space-y-2 mb-3" data-empty-label="No packages match this search." data-placeholder-label="Assign package version..." data-count-label="versions">
                @csrf
                <div class="flex items-center justify-between gap-2">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-500">Assign Package</p>
                        <p class="text-[11px] text-slate-500">Search by package name, slug, version, or type before deploying it to this group.</p>
                    </div>
                    <span class="group-detail-chip rounded-full border border-slate-200 bg-white px-2 py-1 text-[11px] text-slate-600 searchable-select-count">
                        {{ collect($packageVersionOptions ?? [])->count() }} versions
                    </span>
                </div>
                <div class="grid gap-2">
                    <input
                        type="search"
                        class="searchable-select-input rounded border border-slate-300 px-3 py-2 text-sm"
                        placeholder="Search package versions..."
                        autocomplete="off"
                    />
                    <select name="package_version_id" class="searchable-select-control w-full rounded border border-slate-300 px-2 py-1.5 text-sm" required>
                        <option value="">Assign package version...</option>
                        @foreach(($packageVersionOptions ?? collect()) as $option)
                            <option value="{{ $option->id }}" translate="no">{{ $option->package_name }} ({{ $option->package_slug }}) {{ $trWord(\App\Support\Admin\PackageVersionLabel::format($option->version)) }} [{{ $trWord((string) $option->package_type) }}]</option>
                        @endforeach
                    </select>
                    <p class="text-[11px] text-slate-500 searchable-select-empty hidden">No packages match this search.</p>
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <input name="priority" type="number" min="1" max="1000" value="100" placeholder="Priority" class="rounded border border-slate-300 px-2 py-1.5 text-sm" />
                    <input name="stagger_seconds" type="number" min="0" max="3600" value="0" placeholder="Stagger (s)" class="rounded border border-slate-300 px-2 py-1.5 text-sm" />
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <input name="expires_hours" type="number" min="1" max="168" value="24" placeholder="URL expiry (h)" class="rounded border border-slate-300 px-2 py-1.5 text-sm" />
                    <input name="public_base_url" value="{{ $defaultPublicBase ?? '' }}" placeholder="Public base URL" class="rounded border border-slate-300 px-2 py-1.5 text-sm" />
                </div>
                <button class="rounded bg-emerald-600 text-white px-3 py-1.5 text-xs">Add Package</button>
            </form>

            <div class="max-h-80 overflow-auto space-y-2 pr-1">
                @forelse($packages as $pkg)
                    @php
                        $summary = is_array($pkg->run_summary ?? null)
                            ? $pkg->run_summary
                            : ['pending' => 0, 'running' => 0, 'acked' => 0, 'success' => 0, 'failed' => 0];
                    @endphp
                    <div class="group-detail-list-card rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-slate-900 truncate">@if(filled($pkg->package_name ?? null))<span translate="no">{{ $pkg->package_name }}</span>@else Unknown package @endif <span class="text-[11px] text-slate-500">{{ \App\Support\Admin\PackageVersionLabel::format($pkg->package_version ?? null) }}</span></p>
                                <p class="text-[11px] text-slate-500 truncate"><span class="font-mono" translate="no">{{ $pkg->package_slug ?? '-' }}</span> | <span>{{ \App\Support\Admin\JobTypeLabel::label($pkg->job_type) }}</span></p>
                                <p class="text-[11px] text-slate-500">
                                    job: {{ $pkg->job_status }} |
                                    pending: {{ $summary['pending'] ?? 0 }},
                                    running: {{ $summary['running'] ?? 0 }},
                                    success: {{ $summary['success'] ?? 0 }},
                                    failed: {{ $summary['failed'] ?? 0 }}
                                </p>
                            </div>
                            <form method="POST" action="{{ route('admin.groups.packages.remove', [$group->id, $pkg->job_id]) }}" onsubmit="return confirm('Remove this package from group and queue uninstall on all current group devices?');">
                                @csrf
                                @method('DELETE')
                                <button class="rounded border border-red-300 text-red-700 px-2 py-1 text-xs">Remove</button>
                            </form>
                        </div>
                    </div>
                @empty
                    <p class="group-detail-empty text-xs text-slate-500">No package assignments for this group.</p>
                @endforelse
            </div>
        </section>
    </div>

    @include('admin.partials.agent-policy-panel', ['scopeType' => 'group', 'scopeId' => $group->id, 'scopeLabel' => $group->name])
    @include('admin.printing.partials.group-panel', ['group' => $group])

    <script>
        (function () {
            document.querySelectorAll('.searchable-select-form').forEach(function (form) {
                const searchInput = form.querySelector('.searchable-select-input');
                const select = form.querySelector('.searchable-select-control');
                const countLabel = form.querySelector('.searchable-select-count');
                const emptyState = form.querySelector('.searchable-select-empty');
                if (!searchInput || !select) {
                    return;
                }

                const options = Array.from(select.options)
                    .filter(function (option) { return option.value !== ''; })
                    .map(function (option) {
                        return {
                            value: option.value,
                            label: option.textContent || '',
                        };
                    });
                // The texts the server already translated (the first option, the count chip, the empty note) are reused, so a
                // re-rendered list stays in the page language.
                const firstOption = select.options[0];
                const emptyLabel = emptyState ? emptyState.textContent.trim() : '';
                const placeholderLabel = firstOption && firstOption.value === '' ? firstOption.textContent.trim() : '';
                const countTemplate = countLabel ? countLabel.textContent.trim().replace(/\d+/, '{n}') : '';
                const noMatchLabel = emptyLabel;

                const renderOptions = function () {
                    const query = searchInput.value.trim().toLowerCase();
                    const previousValue = select.value;
                    const matches = options.filter(function (item) {
                        return query === '' || item.label.toLowerCase().includes(query);
                    });

                    select.innerHTML = '';
                    const placeholder = document.createElement('option');
                    placeholder.value = '';
                    placeholder.textContent = matches.length > 0 ? placeholderLabel : noMatchLabel;
                    select.appendChild(placeholder);

                    matches.forEach(function (item) {
                        const option = document.createElement('option');
                        option.value = item.value;
                        option.textContent = item.label;
                        if (item.value === previousValue) {
                            option.selected = true;
                        }
                        select.appendChild(option);
                    });

                    if (!matches.some(function (item) { return item.value === previousValue; })) {
                        select.value = '';
                    }

                    if (countLabel) {
                        countLabel.textContent = countTemplate.replace('{n}', String(matches.length));
                    }
                    if (emptyState) {
                        emptyState.classList.toggle('hidden', matches.length > 0);
                        emptyState.textContent = emptyLabel;
                    }
                };

                searchInput.addEventListener('input', renderOptions);
                renderOptions();
            });
        })();
    </script>
    </div>
</x-admin-layout>
