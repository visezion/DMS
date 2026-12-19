<x-admin-layout title="Create group" heading="Create group">
    @php
        $totalDevices = (int) collect($devices ?? [])->count();
        $mode = old('mode', 'static');
        $ruleRows = [];
        foreach ((array) old('rule_attribute', []) as $i => $attr) {
            $ruleRows[] = ['attribute' => (string) $attr, 'op' => (string) (old('rule_op', [])[$i] ?? 'equals'), 'value' => (string) (old('rule_value', [])[$i] ?? '')];
        }
        $ruleRows = array_pad($ruleRows, 3, ['attribute' => '', 'op' => 'equals', 'value' => '']);
        $ruleOps = ['equals' => 'equals', 'not_equals' => 'not equals', 'starts_with' => 'starts with', 'contains' => 'contains', 'in' => 'is one of', 'within' => 'is in or below (OU)'];
        $ruleAttrs = ['ou' => 'OU of the computer', 'hostname' => 'host name', 'os' => 'operating system', 'os_version' => 'OS version', 'agent_version' => 'agent version'];
        $errorClass = 'border-red-500';
    @endphp
    <style>
        .group-create-form .gc-cols-2, .group-create-form .gc-cols-3 { display: grid; gap: 0.75rem; grid-template-columns: minmax(0, 1fr); }
        .group-create-form .gc-rule-head { display: none; }
        /* .ds-field sets display:flex, which beat the hidden attribute: the Members picker stayed visible for a dynamic group. */
        .group-create-form [hidden] { display: none !important; }
        @media (min-width: 640px) {
            .group-create-form .gc-cols-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .group-create-form .gc-cols-3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
            .group-create-form .gc-rule-head { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 0.75rem; }
            .group-create-form .gc-rule-row .ds-label { display: none; }
        }
        .group-create-form .gc-mode { display: flex; align-items: flex-start; gap: 0.5rem; border: 1px solid var(--ds-border); border-radius: var(--ds-radius-sm); padding: 0.75rem; }
    </style>
    <div class="group-create-form space-y-4">
        @include('partials.modern-desk.groups-create')
        <div data-gc-classic><x-ui.page-header title="Create group" description="Create a device group" help="Create the group now. You can always add more members, policies, and packages later." icon="users">
            <x-ui.button variant="ghost" icon="arrow-left" :href="route('admin.groups')">Back to Groups</x-ui.button>
        </x-ui.page-header></div>

        <section class="ds-card"><div class="ds-card__body">
            <form method="POST" action="{{ route('admin.groups.create') }}" class="space-y-5" data-group-create-form>
                @csrf

                <div class="ds-field">
                    <label class="ds-label" for="group-name">Group name</label>
                    <input id="group-name" name="name" value="{{ old('name') }}" placeholder="Finance Workstations - North" required class="ds-input @error('name') {{ $errorClass }} @enderror" />
                    @error('name')<p class="ds-error" role="alert">{{ $message }}</p>@enderror
                </div>

                <div class="ds-field">
                    <label class="ds-label" for="group-description">Description</label>
                    <textarea id="group-description" name="description" placeholder="{{ \App\Support\Admin\UiText::t('Short note about what this group is for.') }}" class="ds-textarea min-h-28 @error('description') {{ $errorClass }} @enderror">{{ old('description') }}</textarea>
                    @error('description')<p class="ds-error" role="alert">{{ $message }}</p>@enderror
                </div>

                <div class="space-y-2">
                    <p class="ds-label">How PCs join this group</p>
                    <div class="gc-cols-2">
                        <label class="gc-mode text-sm">
                            <input type="radio" name="mode" value="static" class="mt-1" @checked($mode !== 'dynamic')>
                            <span><span class="block font-medium">Static</span><span class="block text-xs ds-help">You add and remove PCs by hand.</span></span>
                        </label>
                        <label class="gc-mode text-sm">
                            <input type="radio" name="mode" value="dynamic" class="mt-1" @checked($mode === 'dynamic')>
                            <span><span class="block font-medium">Dynamic: PCs join by a rule</span><span class="block text-xs ds-help">PCs join and leave by a rule, for example every PC in an OU.</span></span>
                        </label>
                    </div>
                </div>

                <div class="space-y-2" data-rule-fields>
                    <p class="ds-help">The OU comes from the directory sync (the computer linked to the PC).</p>
                    <div class="ds-field max-w-xs">
                        <label class="ds-label" for="group-match">Match</label>
                        <select id="group-match" name="match" class="ds-input">
                            <option value="all" @selected(old('match', 'all') === 'all')>all of these are true</option>
                            <option value="any" @selected(old('match', 'all') === 'any')>any of these is true</option>
                        </select>
                    </div>
                    <div class="gc-rule-head ds-label" aria-hidden="true"><span>Field</span><span>Condition</span><span>Value</span></div>
                    @foreach ($ruleRows as $row)
                        <div class="gc-cols-3 gc-rule-row">
                            <div class="ds-field"><label class="ds-label">Field</label>
                                <select name="rule_attribute[]" class="ds-input"><option value=""></option>@foreach ($ruleAttrs as $k => $label)<option value="{{ $k }}" @selected($row['attribute'] === $k)>{{ $label }}</option>@endforeach</select>
                            </div>
                            <div class="ds-field"><label class="ds-label">Condition</label>
                                <select name="rule_op[]" class="ds-input">@foreach ($ruleOps as $k => $label)<option value="{{ $k }}" @selected($row['op'] === $k)>{{ $label }}</option>@endforeach</select>
                            </div>
                            <div class="ds-field"><label class="ds-label">Value</label>
                                <input name="rule_value[]" value="{{ $row['value'] }}" maxlength="500" class="ds-input">
                            </div>
                        </div>
                    @endforeach
                </div>

                <div class="ds-field" data-member-fields>
                    <div class="flex items-center justify-between gap-2">
                        <label class="ds-label" for="group-device-select">Members</label>
                        <span class="text-xs ds-help">{{ $totalDevices }} devices available</span>
                    </div>
                    <input id="group-device-search" type="text" placeholder="Search devices" class="ds-input" />
                    <select id="group-device-select" name="device_ids[]" multiple class="ds-input min-h-72">
                        @foreach($devices as $device)
                            <option value="{{ $device->id }}" @selected(in_array($device->id, (array) old('device_ids', []), true)) translate="no">{{ $device->hostname }}</option>
                        @endforeach
                    </select>
                    <p class="ds-help">Optional. Hold Ctrl/Cmd to select multiple devices.</p>
                </div>

                <x-ui.alert tone="info">
                    Keep it simple: choose a clear name, add a short description, and select members only if you already know them.
                </x-ui.alert>

                <div class="flex flex-wrap items-center gap-2">
                    <x-ui.button variant="primary" type="submit">Create group</x-ui.button>
                    <x-ui.button variant="ghost" :href="route('admin.groups')">Cancel</x-ui.button>
                </div>
            </form>
        </div></section>
    </div>

    <script>
        (function () {
            const deviceSearch = document.getElementById('group-device-search');
            const deviceSelect = document.getElementById('group-device-select');
            if (deviceSearch && deviceSelect) {
                const deviceOptions = Array.from(deviceSelect.options);
                deviceSearch.addEventListener('input', function () {
                    const q = deviceSearch.value.trim().toLowerCase();
                    deviceOptions.forEach(function (option) {
                        option.hidden = !(q === '' || option.text.toLowerCase().includes(q));
                    });
                });
            }

            // A dynamic group takes its members from the rule, a static one from the list. Without this script both parts stay visible.
            const form = document.querySelector('[data-group-create-form]');
            if (!form) return;
            const ruleFields = form.querySelector('[data-rule-fields]');
            const memberFields = form.querySelector('[data-member-fields]');
            const sync = function () {
                const mode = form.querySelector('input[name="mode"]:checked');
                const dynamic = !!mode && mode.value === 'dynamic';
                if (ruleFields) ruleFields.hidden = !dynamic;
                if (memberFields) memberFields.hidden = dynamic;
            };
            form.querySelectorAll('input[name="mode"]').forEach(function (r) { r.addEventListener('change', sync); });
            sync();
        })();
    </script>
</x-admin-layout>
