<x-admin-layout title="Risk To Action Mappings" heading="Endpoint Intelligence">
    @include('admin.endpoint-intelligence.autonomous.partials.subnav', [
        'title' => 'Risk To Action Mapping Manager',
        'short' => 'Risk to action mapping',
        'help' => 'Map findings and incidents into candidate response actions and priorities.',
    ])

    @if(session('status'))
        <div class="ds-alert" data-tone="success" role="status" data-mapping-status>{{ session('status') }}</div>
    @endif

    <style>
        /* The two columns and every field in them may shrink: the grid must not push the page sideways at 1280px. */
        .mapping-shell { grid-template-columns: minmax(0, 1fr); }
        @media (min-width: 1280px) { .mapping-shell { grid-template-columns: minmax(0, 0.9fr) minmax(0, 1.1fr); } }
        .mapping-shell > *, .mapping-shell form, .mapping-shell .grid > * { min-width: 0; }
        .mapping-shell input:not([type=checkbox]), .mapping-shell select { min-width: 0; max-width: 100%; width: 100%; }
    </style>
    <section class="mapping-shell grid gap-5">
        <x-ui.card title="Create Mapping" icon="plus" class="min-w-0">
            <form method="POST" action="{{ route('admin.intelligence.autonomous.mappings.store') }}" class="space-y-4">
                @csrf
                @if($errors->any())
                    <div class="ds-alert" data-tone="danger" role="alert" data-mapping-errors>
                        @foreach($errors->all() as $message)<p>{{ $message }}</p>@endforeach
                    </div>
                @endif
                <div class="grid gap-4 md:grid-cols-2">
                    <div class="md:col-span-2">
                        <input name="name" value="{{ old('name') }}" class="ds-input" placeholder="Malware Containment" required>
                    </div>
                    <input name="trigger_type" value="{{ old('trigger_type') }}" class="ds-input" placeholder="malware_detected" required>
                    <input name="minimum_risk_score" type="number" min="0" max="100" value="{{ old('minimum_risk_score', 0) }}" class="ds-input" placeholder="Minimum risk score">
                    <input name="minimum_severity" value="{{ old('minimum_severity') }}" class="ds-input" placeholder="low / medium / high">
                    <input name="maximum_severity" value="{{ old('maximum_severity') }}" class="ds-input" placeholder="optional max severity">
                    <input name="priority" type="number" min="1" max="1000" value="{{ old('priority', 100) }}" class="ds-input" placeholder="Mapping priority">
                    <input name="maximum_risk_score" type="number" min="0" max="100" value="{{ old('maximum_risk_score') }}" class="ds-input" placeholder="optional max risk score">
                </div>
                <div class="space-y-3">
                    @for($i = 0; $i < 3; $i++)
                        <div class="grid gap-3 rounded-2xl border border-slate-200 bg-slate-50 p-4 md:grid-cols-[1.2fr,0.45fr]">
                            <select name="candidate_actions[{{ $i }}][action_key]" class="ds-select">
                                @foreach($catalog as $entry)
                                    <option value="{{ $entry['key'] }}">{{ $entry['display_name'] }}</option>
                                @endforeach
                            </select>
                            <input type="number" name="candidate_actions[{{ $i }}][priority]" min="1" max="1000" value="{{ $i + 1 }}" class="ds-input" placeholder="Priority">
                        </div>
                    @endfor
                </div>
                <label class="inline-flex items-center gap-3 rounded-xl border px-4 py-3 text-sm" style="border-color:var(--ds-border);background:var(--ds-surface-2)">
                    <input type="checkbox" name="enabled" value="1" checked class="rounded border-slate-300">
                    Enabled
                </label>
                <button class="ds-btn ds-btn--primary">Save Mapping</button>
            </form>
        </x-ui.card>

        <x-ui.card title="Current Mappings" icon="list-checks" class="min-w-0">
            <div class="space-y-4">
                @forelse($mappings as $mapping)
                    <form method="POST" action="{{ route('admin.intelligence.autonomous.mappings.update', $mapping->id) }}" class="rounded-2xl border border-slate-200 bg-slate-50 p-4">
                        @csrf
                        @method('PATCH')
                        <div class="grid gap-4 md:grid-cols-2">
                            <input name="name" value="{{ $mapping->name }}" class="ds-input">
                            <input name="trigger_type" value="{{ $mapping->trigger_type }}" class="ds-input">
                            <input name="minimum_severity" value="{{ $mapping->minimum_severity }}" class="ds-input" placeholder="Minimum severity">
                            <input name="maximum_severity" value="{{ $mapping->maximum_severity }}" class="ds-input" placeholder="Maximum severity">
                            <input type="number" name="minimum_risk_score" value="{{ $mapping->minimum_risk_score }}" class="ds-input" placeholder="Minimum risk">
                            <input type="number" name="maximum_risk_score" value="{{ $mapping->maximum_risk_score }}" class="ds-input" placeholder="Maximum risk">
                        </div>
                        <div class="mt-3 space-y-2">
                            @foreach(($mapping->candidate_actions ?? []) as $index => $candidate)
                                <div class="grid gap-3 md:grid-cols-[1.2fr,0.45fr]">
                                    <select name="candidate_actions[{{ $index }}][action_key]" class="ds-select">
                                        @foreach($catalog as $entry)
                                            <option value="{{ $entry['key'] }}" @selected(($candidate['action_key'] ?? '') === $entry['key'])>{{ $entry['display_name'] }}</option>
                                        @endforeach
                                    </select>
                                    <input type="number" name="candidate_actions[{{ $index }}][priority]" value="{{ $candidate['priority'] ?? ($index + 1) }}" class="ds-input">
                                </div>
                            @endforeach
                        </div>
                        <div class="mt-4 flex flex-wrap items-center gap-4">
                            <input type="number" name="priority" value="{{ $mapping->priority }}" class="ds-input" placeholder="Mapping priority">
                            <label class="inline-flex items-center gap-2 text-sm text-slate-700">
                                <input type="checkbox" name="enabled" value="1" @checked($mapping->enabled) class="rounded border-slate-300">
                                Enabled
                            </label>
                            <button class="ds-btn ds-btn--primary">Update Mapping</button>
                        </div>
                    </form>
                @empty
                    <x-ui.empty title="No risk-to-action mappings yet." text="Create a mapping to connect a finding type to the actions DMS may propose." icon="list-checks" />
                @endforelse
            </div>
        </x-ui.card>
    </section>
</x-admin-layout>
