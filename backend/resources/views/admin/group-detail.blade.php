<x-admin-layout title="Group Detail" heading="Group Detail">
    @php
        $members = $members ?? collect();
        $policies = $policies ?? collect();
        $packages = $packages ?? collect();
        $availableDevices = collect($availableDevices ?? []);
        // An option holds plain text only, so its status word is translated here and the whole option is marked as data.
        $trWord = fn (string $word): string => app(\App\Support\UiTextLocalizer::class)->translatePlain($word, app()->getLocale())['text'];
        $isDynamic = \App\Services\Groups\DynamicDeviceGroups::isDynamic($group);
        $printingInfo = auth()->user()?->hasPermission('printing.view') ? app(\App\Services\Printing\PrintingOverview::class)->forGroup($group) : null;
        $card = 'rounded-2xl border border-slate-200 bg-white p-5 shadow-sm';
        $input = 'mt-1 block w-full rounded-lg border border-slate-300 px-3 py-2 text-sm';
        // Red border and the message under a field that failed validation (the page-level summary lists the other errors).
        $inputFor = fn (string $field): string => $input.($errors->has($field) ? ' border-red-500' : '');
        $tabs = [
            ['label' => 'PCs', 'url' => '#pcs', 'icon' => 'monitor', 'active' => true],
            ['label' => 'Software', 'url' => '#software', 'icon' => 'package'],
            ['label' => 'Policies', 'url' => '#policies', 'icon' => 'scroll-text'],
        ];
        if ($printingInfo) {
            $tabs[] = ['label' => 'Printing', 'url' => '#printing', 'icon' => 'printer'];
        }
        $tabs[] = ['label' => 'Advanced', 'url' => '#advanced', 'icon' => 'settings'];
    @endphp
    <style>
        .group-detail-shell section[id] { scroll-margin-top: 5rem; }
        .group-detail-shell .gd-rule-head { display: none; }
        @media (min-width: 640px) {
            .group-detail-shell .gd-cols-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .group-detail-shell .gd-cols-3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
            .group-detail-shell .gd-cols-4 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .group-detail-shell .gd-rule-head { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); }
            .group-detail-shell .gd-rule-row > label > span { display: none; }
            .group-detail-shell .gd-rule-row > label > select, .group-detail-shell .gd-rule-row > label > input { margin-top: 0; }
        }
        @media (min-width: 1024px) {
            .group-detail-shell .gd-cols-4 { grid-template-columns: repeat(4, minmax(0, 1fr)); }
        }
        .group-detail-shell section[id][hidden] { display: none; }
        .group-detail-shell summary { cursor: pointer; }
        .group-detail-shell details > summary { list-style: none; }
        .group-detail-shell details > summary::-webkit-details-marker { display: none; }
    </style>
    <div class="group-detail-shell space-y-5">
        @include('partials.modern-desk.group-detail')
        <div class="space-y-5" data-gd-classic>
        <x-ui.page-header :title="$group->name" description="Device group" :help="($group->description ?: 'No description').'. Last update: '.$group->updated_at.'. Manage the members, policies and packages of this group below.'" icon="users">
            <x-ui.button variant="ghost" icon="arrow-left" :href="route('admin.groups')">Back to Groups</x-ui.button>
            <form method="POST" action="{{ route('admin.groups.delete', $group->id) }}" onsubmit="return confirm('Delete this group? Members will be detached and cleanup jobs will be queued.');">
                @csrf
                @method('DELETE')
                <x-ui.button variant="secondary" icon="trash-2" type="submit" style="color: var(--ds-danger-fg);">Delete Group</x-ui.button>
            </form>
        </x-ui.page-header>

        <div class="flex flex-wrap items-center gap-2" data-group-kind="{{ $isDynamic ? 'dynamic' : 'static' }}">
            @if ($isDynamic)
                <x-ui.badge tone="info" icon="refresh-cw">Dynamic rule</x-ui.badge>
            @else
                <x-ui.badge tone="neutral" icon="users">Static</x-ui.badge>
            @endif
            @if (filled($group->description))
                <span class="text-sm text-slate-600" translate="no">{{ $group->description }}</span>
            @endif
        </div>

        <section class="ds-stats" aria-label="Group summary">
            <x-ui.stat label="PCs" :value="$members->count()" icon="monitor" href="#pcs" />
            <x-ui.stat label="Policies" :value="$policies->count()" icon="scroll-text" href="#policies" />
            <x-ui.stat label="Packages" :value="$packages->count()" icon="package" href="#software" />
            @if ($printingInfo)
                <x-ui.stat label="Printers" :value="$printingInfo['printers']->count()" icon="printer" href="#printing" />
                <x-ui.stat label="Print profiles" :value="count($printingInfo['profiles'])" icon="file-text" href="#printing" />
            @endif
        </section>

        </div>

        <x-ui.tabs :items="$tabs" label="Group sections" :tablist="true" />

        {{-- PCs: who is in the group and how PCs join it. --}}
        <section id="pcs" role="tabpanel" aria-labelledby="tab-pcs" data-gd-panel class="{{ $card }}" data-group-membership="{{ $isDynamic ? 'dynamic' : 'static' }}">
            <h2 class="text-base font-semibold text-slate-900">PCs in this group</h2>
            @if ($isDynamic)
                <p class="mt-1 text-sm text-slate-600" data-dynamic-members-note>The members follow the rule above; they are updated every 15 minutes and after each directory sync.</p>
            @else
                <form method="POST" action="{{ route('admin.groups.members.add', $group->id) }}" class="searchable-select-form mt-3 rounded-xl border border-slate-200 p-3" data-empty-label="No devices match this search." data-placeholder-label="Add device..." data-count-label="available">
                    @csrf
                    <div class="grid gap-3 gd-cols-2">
                        <label class="block text-sm font-medium text-slate-700">
                            <span class="flex flex-wrap items-center justify-between gap-2"><span>Find a PC by host name</span> <span class="text-xs font-normal text-slate-500 searchable-select-count">{{ $availableDevices->count() }} available</span></span>
                            <input type="search" class="searchable-select-input {{ $input }}" placeholder="Search devices by hostname..." autocomplete="off" />
                        </label>
                        <div class="block text-sm font-medium text-slate-700">
                            <label class="block"><span>PC to add</span>
                                <select name="device_id" class="searchable-select-control {{ $inputFor('device_id') }}" required>
                                    <option value="">Add device...</option>
                                    @foreach($availableDevices as $device)
                                        <option value="{{ $device->id }}" translate="no">{{ $device->hostname }}</option>
                                    @endforeach
                                </select>
                            </label>
                            @error('device_id')<p class="mt-1 text-xs text-red-700" role="alert">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    <p class="mt-2 text-xs text-slate-500 searchable-select-empty hidden">No devices match this search.</p>
                    <p class="mt-2 text-xs text-slate-500 searchable-select-none hidden">Every PC is already in this group.</p>
                    <div class="mt-3"><x-ui.button variant="primary" size="sm" icon="plus" type="submit">Add</x-ui.button></div>
                </form>
            @endif

            <div class="mt-4 max-h-80 overflow-auto divide-y divide-slate-200 rounded-xl border border-slate-200">
                @forelse($members as $member)
                    <div class="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
                        <div class="min-w-0">
                            <p class="truncate text-sm font-medium text-slate-900" translate="no">{{ $member->hostname }}</p>
                            <p class="text-xs text-slate-500"><span>status:</span> <span>{{ $member->status }}</span> | <span>agent:</span> <span translate="no">{{ $member->agent_version }}</span></p>
                        </div>
                        @unless ($isDynamic)
                            <form method="POST" action="{{ route('admin.groups.members.remove', [$group->id, $member->device_id]) }}" onsubmit="return confirm('Remove this PC from the group? DMS queues remove jobs for the policies and uninstalls for the software of the group on it.');">
                                @csrf
                                @method('DELETE')
                                <x-ui.button size="sm" type="submit">Remove</x-ui.button>
                            </form>
                        @endunless
                    </div>
                @empty
                    <p class="px-3 py-3 text-sm text-slate-500">No members yet.</p>
                @endforelse
            </div>

            @php
                $ruleRows = $isDynamic ? $group->dynamic_rule['conditions'] : [];
                $ruleRows = array_pad($ruleRows, max(3, count($ruleRows) + 1), ['attribute' => '', 'op' => 'equals', 'value' => '']);
                $ruleOps = ['equals' => 'equals', 'not_equals' => 'not equals', 'starts_with' => 'starts with', 'contains' => 'contains', 'in' => 'is one of', 'within' => 'is in or below (OU)'];
                $ruleAttrs = ['ou' => 'OU of the computer', 'hostname' => 'host name', 'os' => 'operating system', 'os_version' => 'OS version', 'agent_version' => 'agent version'];
            @endphp
            @if (auth()->user()?->hasPermission('groups.write'))
                <div class="mt-5 border-t border-slate-200 pt-4">
                    <h3 class="text-sm font-semibold text-slate-900">How PCs join this group</h3>
                    <form method="POST" action="{{ route('admin.groups.dynamic.save', $group->id) }}" class="mt-2 space-y-3" data-membership-form>
                        @csrf
                        <div class="grid gap-2 gd-cols-2">
                            <label class="flex items-start gap-2 rounded-xl border border-slate-200 p-3 text-sm">
                                <input type="radio" name="mode" value="static" class="mt-1" @checked(! $isDynamic)>
                                <span><span class="block font-medium text-slate-900">Static</span><span class="block text-xs text-slate-600">You add and remove PCs by hand.</span></span>
                            </label>
                            <label class="flex items-start gap-2 rounded-xl border border-slate-200 p-3 text-sm">
                                <input type="radio" name="mode" value="dynamic" class="mt-1" @checked($isDynamic)>
                                <span><span class="block font-medium text-slate-900">Dynamic: PCs join by a rule</span><span class="block text-xs text-slate-600">PCs join and leave by a rule, for example every PC in an OU.</span></span>
                            </label>
                        </div>
                        <div class="space-y-2" data-rule-fields>
                            <p class="text-xs text-slate-500">The OU comes from the directory sync (the computer linked to the PC).</p>
                            <label class="block max-w-xs text-xs font-medium text-slate-600"><span>Match</span>
                                <select name="match" class="{{ $input }}">
                                    <option value="all" @selected(($group->dynamic_rule['match'] ?? 'all') === 'all')>all of these are true</option>
                                    <option value="any" @selected(($group->dynamic_rule['match'] ?? 'all') === 'any')>any of these is true</option>
                                </select>
                            </label>
                            <div class="gd-rule-head gap-2 text-xs font-medium text-slate-600" aria-hidden="true"><span>Field</span><span>Condition</span><span>Value</span></div>
                            @foreach ($ruleRows as $row)
                                <div class="grid gap-2 gd-cols-3 gd-rule-row">
                                    <label class="block text-xs font-medium text-slate-600"><span>Field</span>
                                        <select name="rule_attribute[]" class="{{ $input }}"><option value=""></option>@foreach ($ruleAttrs as $k => $label)<option value="{{ $k }}" @selected($row['attribute'] === $k)>{{ $label }}</option>@endforeach</select>
                                    </label>
                                    <label class="block text-xs font-medium text-slate-600"><span>Condition</span>
                                        <select name="rule_op[]" class="{{ $input }}">@foreach ($ruleOps as $k => $label)<option value="{{ $k }}" @selected($row['op'] === $k)>{{ $label }}</option>@endforeach</select>
                                    </label>
                                    <label class="block text-xs font-medium text-slate-600"><span>Value</span>
                                        <input name="rule_value[]" value="{{ $row['value'] }}" maxlength="500" list="group-ou-paths" class="{{ $input }}">
                                    </label>
                                </div>
                            @endforeach
                            <datalist id="group-ou-paths">@foreach ($ouPaths as $path)<option value="{{ $path }}">@endforeach</datalist>
                        </div>
                        <x-ui.button variant="primary" size="sm" type="submit">Save membership</x-ui.button>
                    </form>
                    @if ($isDynamic)
                        <div class="mt-3 flex flex-wrap items-start gap-3">
                            <form method="POST" action="{{ route('admin.groups.dynamic.sync', $group->id) }}">@csrf<x-ui.button size="sm" icon="refresh-cw" type="submit">Update members now</x-ui.button></form>
                            <details class="text-xs">
                                <summary class="cursor-pointer py-1.5 text-slate-600 underline">Update past the safety limit</summary>
                                <form method="POST" action="{{ route('admin.groups.dynamic.sync', $group->id) }}" class="mt-2 flex flex-wrap items-end gap-2">
                                    @csrf
                                    <input type="hidden" name="force" value="1">
                                    <input name="confirm" required maxlength="10" placeholder="Type SYNC" class="rounded-lg border border-slate-300 px-2 py-1.5 text-xs">
                                    <x-ui.button size="sm" type="submit" style="color: var(--ds-danger-fg);">Update anyway</x-ui.button>
                                </form>
                            </details>
                        </div>
                    @endif
                </div>
            @endif
        </section>

        {{-- Software: the packages deployed to the group. --}}
        <section id="software" role="tabpanel" aria-labelledby="tab-software" data-gd-panel class="{{ $card }}">
            <h2 class="text-base font-semibold text-slate-900">Software for this group</h2>
            <p class="mt-1 text-sm text-slate-600">Packages deployed to every PC of this group.</p>
            @error('group_package')
                <div class="mt-3 rounded-lg border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-700">{{ $message }}</div>
            @enderror
            <div class="mt-3 max-h-80 overflow-auto divide-y divide-slate-200 rounded-xl border border-slate-200">
                @forelse($packages as $pkg)
                    @php
                        $summary = is_array($pkg->run_summary ?? null)
                            ? $pkg->run_summary
                            : ['pending' => 0, 'running' => 0, 'acked' => 0, 'success' => 0, 'failed' => 0];
                    @endphp
                    <div class="flex flex-wrap items-start justify-between gap-2 px-3 py-2">
                        <div class="min-w-0">
                            <p class="truncate text-sm font-medium text-slate-900">@if(filled($pkg->package_name ?? null))<span translate="no">{{ $pkg->package_name }}</span>@else Unknown package @endif <span class="text-xs font-normal text-slate-500">{{ \App\Support\Admin\PackageVersionLabel::format($pkg->package_version ?? null) }}</span></p>
                            <p class="truncate text-xs text-slate-500"><span class="font-mono" translate="no">{{ $pkg->package_slug ?? '-' }}</span> | <span>{{ \App\Support\Admin\JobTypeLabel::label($pkg->job_type) }}</span></p>
                            <p class="text-xs text-slate-500">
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
                            <x-ui.button size="sm" type="submit">Remove</x-ui.button>
                        </form>
                    </div>
                @empty
                    <p class="px-3 py-3 text-sm text-slate-500">No package assignments for this group.</p>
                @endforelse
            </div>

            <form method="POST" action="{{ route('admin.groups.packages.add', $group->id) }}" class="searchable-select-form mt-4 rounded-xl border border-slate-200 p-3" data-empty-label="No packages match this search." data-placeholder-label="Assign package version..." data-count-label="versions">
                @csrf
                <h3 class="text-sm font-semibold text-slate-900">Assign Package</h3>
                <div class="mt-2 grid gap-3 gd-cols-2">
                    <label class="block text-sm font-medium text-slate-700">
                        <span class="flex flex-wrap items-center justify-between gap-2"><span>Find a package</span> <span class="text-xs font-normal text-slate-500 searchable-select-count">{{ collect($packageVersionOptions ?? [])->count() }} {{ collect($packageVersionOptions ?? [])->count() === 1 ? 'version' : 'versions' }}</span></span>
                        <input type="search" class="searchable-select-input {{ $input }}" placeholder="Search package versions..." autocomplete="off" />
                    </label>
                    <label class="block text-sm font-medium text-slate-700"><span>Package version</span>
                        <select name="package_version_id" class="searchable-select-control {{ $inputFor('package_version_id') }}" required>
                            <option value="">Assign package version...</option>
                            @foreach(($packageVersionOptions ?? collect()) as $option)
                                <option value="{{ $option->id }}" translate="no">{{ $option->package_name }} ({{ $option->package_slug }}) {{ $trWord(\App\Support\Admin\PackageVersionLabel::format($option->version)) }} [{{ $trWord((string) $option->package_type) }}]</option>
                            @endforeach
                        </select>
                        @error('package_version_id')<p class="mt-1 text-xs text-red-700" role="alert">{{ $message }}</p>@enderror
                    </label>
                </div>
                <p class="mt-2 text-xs text-slate-500 searchable-select-empty hidden">No packages match this search.</p>
                <p class="mt-2 text-xs text-slate-500 searchable-select-none hidden">Every package version is already assigned to this group.</p>
                <div class="mt-3 grid gap-3 gd-cols-4">
                    <label class="block text-xs font-medium text-slate-600"><span>Priority</span>
                        <input name="priority" type="number" min="1" max="1000" value="100" class="{{ $inputFor('priority') }}" />@error('priority')<span class="mt-1 block text-xs text-red-700" role="alert">{{ $message }}</span>@enderror
                    </label>
                    <label class="block text-xs font-medium text-slate-600"><span>Stagger between PCs (seconds)</span>
                        <input name="stagger_seconds" type="number" min="0" max="3600" value="0" class="{{ $inputFor('stagger_seconds') }}" />@error('stagger_seconds')<span class="mt-1 block text-xs text-red-700" role="alert">{{ $message }}</span>@enderror
                    </label>
                    <label class="block text-xs font-medium text-slate-600"><span>Download link valid for (hours)</span>
                        <input name="expires_hours" type="number" min="1" max="168" value="24" class="{{ $inputFor('expires_hours') }}" />@error('expires_hours')<span class="mt-1 block text-xs text-red-700" role="alert">{{ $message }}</span>@enderror
                    </label>
                    <label class="block text-xs font-medium text-slate-600"><span>Server address PCs download from</span>
                        <input name="public_base_url" value="{{ old('public_base_url', $defaultPublicBase ?? '') }}" class="{{ $inputFor('public_base_url') }}" />@error('public_base_url')<span class="mt-1 block text-xs text-red-700" role="alert">{{ $message }}</span>@enderror
                    </label>
                </div>
                <div class="mt-3"><x-ui.button variant="primary" size="sm" icon="plus" type="submit">Add Package</x-ui.button></div>
            </form>
        </section>

        {{-- Policies --}}
        <section id="policies" role="tabpanel" aria-labelledby="tab-policies" data-gd-panel class="{{ $card }}">
            <h2 class="text-base font-semibold text-slate-900">Policies of this group</h2>
            <p class="mt-1 text-sm text-slate-600">Settings applied to every PC of this group.</p>
            @error('group_policy')
                <div class="mt-3 rounded-lg border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-700">{{ $message }}</div>
            @enderror
            <div class="mt-3 max-h-80 overflow-auto divide-y divide-slate-200 rounded-xl border border-slate-200">
                @forelse($policies as $policy)
                    <div class="flex flex-wrap items-start justify-between gap-2 px-3 py-2">
                        <div class="min-w-0">
                            <p class="truncate text-sm font-medium text-slate-900" translate="no">{{ $policy->policy_name }}</p>
                            <p class="truncate font-mono text-xs text-slate-500">{{ $policy->policy_slug }}</p>
                            <p class="text-xs text-slate-500"><span>version:</span> {{ $policy->version_number }} | <span>status:</span> <span translate="no">{{ $trWord((string) $policy->policy_version_status) }}</span></p>
                        </div>
                        <form method="POST" action="{{ route('admin.groups.policies.remove', [$group->id, $policy->assignment_id]) }}" onsubmit="return confirm('Remove this policy from the group? DMS queues remove jobs on every PC of the group.');">
                            @csrf
                            @method('DELETE')
                            <x-ui.button size="sm" type="submit">Remove</x-ui.button>
                        </form>
                    </div>
                @empty
                    <p class="px-3 py-3 text-sm text-slate-500">No policy assignments for this group.</p>
                @endforelse
            </div>

            <form method="POST" action="{{ route('admin.groups.policies.add', $group->id) }}" class="searchable-select-form mt-4 rounded-xl border border-slate-200 p-3" data-empty-label="No policies match this search." data-placeholder-label="Assign policy version..." data-count-label="versions">
                @csrf
                <h3 class="text-sm font-semibold text-slate-900">Assign Policy</h3>
                <div class="mt-2 grid gap-3 gd-cols-2">
                    <label class="block text-sm font-medium text-slate-700">
                        <span class="flex flex-wrap items-center justify-between gap-2"><span>Find a policy</span> <span class="text-xs font-normal text-slate-500 searchable-select-count">{{ collect($policyVersionOptions ?? [])->count() }} {{ collect($policyVersionOptions ?? [])->count() === 1 ? 'version' : 'versions' }}</span></span>
                        <input type="search" class="searchable-select-input {{ $input }}" placeholder="Search policy versions..." autocomplete="off" />
                    </label>
                    <label class="block text-sm font-medium text-slate-700"><span>Policy version</span>
                        <select name="policy_version_id" class="searchable-select-control {{ $inputFor('policy_version_id') }}" required>
                            <option value="">Assign policy version...</option>
                            @foreach(($policyVersionOptions ?? collect()) as $option)
                                <option value="{{ $option->id }}" translate="no">{{ $option->policy_name }} ({{ $option->policy_slug }}) v{{ $option->version_number }} [{{ $trWord((string) $option->status) }}]</option>
                            @endforeach
                        </select>
                        @error('policy_version_id')<p class="mt-1 text-xs text-red-700" role="alert">{{ $message }}</p>@enderror
                    </label>
                </div>
                <p class="mt-2 text-xs text-slate-500 searchable-select-empty hidden">No policies match this search.</p>
                <p class="mt-2 text-xs text-slate-500 searchable-select-none hidden">Every policy version is already assigned to this group.</p>
                <div class="mt-3 space-y-1">
                    <label class="flex items-center gap-2 text-sm text-slate-700">
                        <input type="checkbox" name="queue_now" value="1" checked>
                        Queue apply policy now
                    </label>
                    <label class="flex items-center gap-2 text-sm text-slate-700" title="A privileged policy (runs commands as SYSTEM) is limited in how many devices it reaches unless you confirm.">
                        <input type="checkbox" name="confirm_wide_scope" value="1">
                        Confirm wide scope for a privileged policy
                    </label>
                </div>
                <div class="mt-3"><x-ui.button variant="primary" size="sm" icon="plus" type="submit">Add Policy</x-ui.button></div>
            </form>
        </section>

        {{-- Printing --}}
        @include('admin.printing.partials.group-panel', ['group' => $group, 'info' => $printingInfo])

        {{-- Advanced: rare and risky settings, folded away. --}}
        <section id="advanced" role="tabpanel" aria-labelledby="tab-advanced" data-gd-panel class="{{ $card }}">
            <h2 class="text-base font-semibold text-slate-900">Advanced</h2>
            <p class="mt-1 text-sm text-slate-600">Rarely needed settings. Open one only when you know you need it.</p>

            <details class="mt-3 rounded-xl border border-slate-200" data-kiosk-lockdown @if ($errors->has('group_policy')) open @endif>
                <summary class="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
                    <span class="text-sm font-semibold text-slate-900">Kiosk Lockdown Bundle</span>
                    <span class="text-xs text-slate-500">Target: <span class="font-semibold" translate="no">{{ $group->name }}</span></span>
                </summary>
                <div class="border-t border-slate-200 p-4">
                    <div class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900">This locks down every PC of this group: users lose access to the tools ticked below.</div>
                    <p class="mt-2 text-xs text-slate-500">Applies composable lockdown controls to this group using your existing policy engine.</p>
                    <form method="POST" action="{{ route('admin.groups.kiosk-lockdown', $group->id) }}" class="mt-3 space-y-3">
                        @csrf
                        @error('group_policy')
                            <div class="rounded-lg border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-700">{{ $message }}</div>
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
                                <label class="rounded-xl border border-slate-200 px-3 py-2">
                                    <span class="flex flex-wrap items-start justify-between gap-2">
                                        <span class="text-sm font-medium text-slate-900">{{ $section['label'] ?? $toggle }}</span>
                                        @if ($allAssigned)
                                            <x-ui.badge tone="success">assigned</x-ui.badge>
                                        @else
                                            <x-ui.badge tone="neutral">not fully assigned</x-ui.badge>
                                        @endif
                                    </span>
                                    <span class="mt-2 flex items-center gap-2 text-xs text-slate-600">
                                        <input type="checkbox" name="{{ $toggle }}" value="1" checked class="rounded border-slate-300">
                                        <span>Include in rollout</span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                        <label class="flex items-center gap-2 text-sm text-slate-700">
                            <input type="checkbox" name="queue_now" value="1" checked class="rounded border-slate-300">
                            Queue policy jobs to current group members now
                        </label>
                        <x-ui.button variant="primary" size="sm" type="submit">Apply Kiosk Lockdown Bundle</x-ui.button>
                    </form>
                </div>
            </details>

            <details class="mt-3 rounded-xl border border-slate-200" data-agent-policy @if ($errors->has('agent_policy') || $errors->has('confirm_password')) open @endif>
                <summary class="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
                    <span class="text-sm font-semibold text-slate-900">Agent policy</span>
                    <span class="text-xs text-slate-500">Remote commands, download origins and inventory timing</span>
                </summary>
                <div class="border-t border-slate-200 p-4">
                    @include('admin.partials.agent-policy-panel', ['scopeType' => 'group', 'scopeId' => $group->id, 'scopeLabel' => $group->name])
                </div>
            </details>
        </section>
    </div>

    <script>
        (function () {
            document.querySelectorAll('.searchable-select-form').forEach(function (form) {
                const searchInput = form.querySelector('.searchable-select-input');
                const select = form.querySelector('.searchable-select-control');
                const countLabel = form.querySelector('.searchable-select-count');
                const emptyState = form.querySelector('.searchable-select-empty');
                const noneState = form.querySelector('.searchable-select-none');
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
                    // No match for a typed search is different from nothing left to choose from at all.
                    const searching = query !== '';
                    placeholder.textContent = matches.length > 0 || !searching ? placeholderLabel : noMatchLabel;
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
                        // "1 version", not "1 versions" (the Turkish text has no plural form to change).
                        const template = matches.length === 1 ? countTemplate.replace(/(version|PC|device)s\b/, '$1') : countTemplate;
                        countLabel.textContent = template.replace('{n}', String(matches.length));
                    }
                    if (emptyState) {
                        emptyState.classList.toggle('hidden', matches.length > 0 || !searching);
                        emptyState.textContent = emptyLabel;
                    }
                    if (noneState) {
                        noneState.classList.toggle('hidden', options.length > 0);
                    }
                };

                searchInput.addEventListener('input', renderOptions);
                renderOptions();
            });

            // The rule fields only matter for a dynamic group. They stay in the form (so saving works) and are only hidden
            // for "Static"; without this script they are simply always visible.
            const membershipForm = document.querySelector('[data-membership-form]');
            if (membershipForm) {
                const ruleFields = membershipForm.querySelector('[data-rule-fields]');
                const syncRuleFields = function () {
                    const mode = membershipForm.querySelector('input[name="mode"]:checked');
                    if (ruleFields) {
                        ruleFields.hidden = !mode || mode.value !== 'dynamic';
                    }
                };
                membershipForm.querySelectorAll('input[name="mode"]').forEach(function (radio) {
                    radio.addEventListener('change', syncRuleFields);
                });
                syncRuleFields();
            }

            // Section tabs: one section at a time, the open one is kept in the URL hash (#software, #printing ...). Without this
            // script every section stays visible and the strip only jumps down the page.
            const tabs = Array.from(document.querySelectorAll('.group-detail-shell .ds-tabs .ds-tab'));
            const panels = tabs.map(function (tab) {
                return { tab: tab, id: (tab.getAttribute('href') || '').replace(/^#/, '') };
            }).map(function (item) {
                item.panel = document.getElementById(item.id);
                return item;
            }).filter(function (item) { return item.panel; });
            if (panels.length > 0) {
                const showTab = function () {
                    let current = window.location.hash.replace(/^#/, '');
                    // A link to something inside a section (an anchor in the printing panel) opens the section holding it.
                    let target = current ? document.getElementById(current) : null;
                    let active = panels.find(function (item) { return item.id === current; })
                        || (target && panels.find(function (item) { return item.panel.contains(target); }))
                        || panels[0];
                    panels.forEach(function (item) {
                        const on = item === active;
                        item.panel.hidden = !on;
                        item.tab.classList.toggle('is-active', on);
                        item.tab.setAttribute('aria-selected', on ? 'true' : 'false');
                        if (on) { item.tab.setAttribute('aria-current', 'page'); } else { item.tab.removeAttribute('aria-current'); }
                    });
                };
                window.addEventListener('hashchange', showTab);
                showTab();

                // A form posted from a section returns to the same section (the browser keeps the fragment of the address it posted to).
                document.querySelectorAll('.group-detail-shell form[action]').forEach(function (form) {
                    const holder = panels.find(function (item) { return item.panel.contains(form); });
                    if (holder && (form.getAttribute('action') || '').indexOf('#') === -1) {
                        form.setAttribute('action', form.getAttribute('action') + '#' + holder.id);
                    }
                });
            }
        })();
    </script>
</x-admin-layout>
