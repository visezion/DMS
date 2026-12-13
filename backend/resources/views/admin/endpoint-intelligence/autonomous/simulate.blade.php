<x-admin-layout title="Autonomous Response Simulation" heading="Endpoint Intelligence">
    @include('admin.endpoint-intelligence.autonomous.partials.subnav', [
        'title' => 'Simulation And Manual Evaluation',
        'short' => 'Try a decision safely',
        'help' => 'Preview confidence, rationale, and execution mode before allowing autonomous actions.',
    ])

    @php
        $simErr = old('trigger_source') === 'manual_simulation';
        $evalErr = old('trigger_source') === 'manual_evaluation';
        $field = 'mt-1 w-full rounded-xl border border-slate-300 px-4 py-3';
        $label = 'block text-xs font-medium normal-case tracking-wide text-slate-500';
        $triggerTypes = ['malware_detected', 'suspicious_login', 'cpu_anomaly_high', 'repeated_non_compliance', 'suspicious_network_burst', 'repeated_agent_failure', 'policy_drift_detected', 'agent_health_degradation', 'sharply_elevated_device_risk', 'protection_not_enforced', 'protection_overlay_critical', 'protection_overlay_exhausted', 'protection_volume_failed', 'protection_state_not_durable', 'protection_engine_unreachable', 'protection_maintenance_failures'];
        $severities = ['low', 'medium', 'high', 'critical'];
        $modes = ['recommend_only', 'approval_required', 'auto_execute'];
    @endphp
    <section class="mt-5 grid gap-5 xl:grid-cols-[0.95fr,1.05fr]">
        <article class="min-w-0 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h3 class="text-lg font-semibold text-slate-900">Simulate Decision</h3>
            <p class="mt-1 text-sm text-slate-500">Nothing is run and nothing is saved: the preview on the right shows what DMS would recommend.</p>
            <form method="POST" action="{{ route('admin.intelligence.autonomous.simulate.run') }}" class="mt-4 space-y-4">
                @csrf
                <input type="hidden" name="trigger_source" value="manual_simulation">
                <div class="grid gap-4 md:grid-cols-2">
                    <div>
                        <label class="{{ $label }}" for="sim-trigger-type">Trigger type</label>
                        <select id="sim-trigger-type" name="trigger_type" class="{{ $field }}" required>
                            @foreach($triggerTypes as $type)
                                <option value="{{ $type }}" @selected(old('trigger_type', 'malware_detected') === $type)>{{ \App\Support\EnumLabel::words($type) }}</option>
                            @endforeach
                        </select>
                        @include('admin.endpoint-intelligence.autonomous.partials.field-error', ['name' => 'trigger_type', 'active' => $simErr])
                    </div>
                    <div>
                        <label class="{{ $label }}" for="sim-device">Device</label>
                        <select id="sim-device" name="device_id" class="{{ $field }}">
                            <option value="">Select device</option>
                            @foreach($devices as $device)
                                <option value="{{ $device->id }}" translate="no">{{ $device->hostname }}</option>
                            @endforeach
                        </select>
                        @include('admin.endpoint-intelligence.autonomous.partials.field-error', ['name' => 'device_id', 'active' => $simErr])
                    </div>
                    <div>
                        <label class="{{ $label }}" for="sim-finding">Finding</label>
                        <select id="sim-finding" name="finding_id" class="{{ $field }}">
                            <option value="">Select finding</option>
                            @foreach($findings as $finding)
                                <option value="{{ $finding->id }}" translate="no">{{ $finding->finding_type }} · {{ $finding->device_id }}</option>
                            @endforeach
                        </select>
                        @include('admin.endpoint-intelligence.autonomous.partials.field-error', ['name' => 'finding_id', 'active' => $simErr])
                    </div>
                    <div>
                        <label class="{{ $label }}" for="sim-incident">Incident</label>
                        <select id="sim-incident" name="incident_id" class="{{ $field }}">
                            <option value="">Select incident</option>
                            @foreach($incidents as $incident)
                                <option value="{{ $incident->id }}" translate="no">{{ $incident->title }}</option>
                            @endforeach
                        </select>
                        @include('admin.endpoint-intelligence.autonomous.partials.field-error', ['name' => 'incident_id', 'active' => $simErr])
                    </div>
                    <div>
                        <label class="{{ $label }}" for="sim-severity">Severity</label>
                        <select id="sim-severity" name="severity" class="{{ $field }}">
                            @foreach($severities as $severity)
                                <option value="{{ $severity }}" @selected(old('severity', 'high') === $severity)>{{ ucfirst($severity) }}</option>
                            @endforeach
                        </select>
                        @include('admin.endpoint-intelligence.autonomous.partials.field-error', ['name' => 'severity', 'active' => $simErr])
                    </div>
                    <div>
                        <label class="{{ $label }}" for="sim-risk">Risk score (0 to 100)</label>
                        <input id="sim-risk" type="number" min="0" max="100" name="risk_score" value="{{ old('risk_score', 85) }}" class="{{ $field }}">
                        @include('admin.endpoint-intelligence.autonomous.partials.field-error', ['name' => 'risk_score', 'active' => $simErr])
                    </div>
                    <div class="md:col-span-2">
                        <label class="{{ $label }}" for="sim-mode">Requested mode</label>
                        <select id="sim-mode" name="requested_mode" class="{{ $field }}">
                            <option value="">Decided by the autonomy policy</option>
                            @foreach($modes as $mode)
                                <option value="{{ $mode }}">{{ \App\Support\EnumLabel::words($mode) }}</option>
                            @endforeach
                        </select>
                        @include('admin.endpoint-intelligence.autonomous.partials.field-error', ['name' => 'requested_mode', 'active' => $simErr])
                    </div>
                </div>
                <button class="rounded-xl bg-ink px-4 py-2.5 text-sm font-medium text-white">Run Simulation</button>
            </form>

            <h3 class="mt-8 text-lg font-semibold text-slate-900">Manual Evaluation</h3>
            <p class="mt-1 text-sm text-slate-500">Creates a real decision that appears on the Decisions page. Pick a device, or leave it empty for a decision about the whole fleet.</p>
            <form method="POST" action="{{ route('admin.intelligence.autonomous.evaluate') }}" class="mt-4 space-y-4">
                @csrf
                <input type="hidden" name="trigger_source" value="manual_evaluation">
                <div class="grid gap-4 md:grid-cols-2">
                    <div>
                        <label class="{{ $label }}" for="eval-trigger-type">Trigger type</label>
                        <select id="eval-trigger-type" name="trigger_type" class="{{ $field }}" required>
                            @foreach($triggerTypes as $type)
                                <option value="{{ $type }}" @selected($type === 'suspicious_login')>{{ \App\Support\EnumLabel::words($type) }}</option>
                            @endforeach
                        </select>
                        @include('admin.endpoint-intelligence.autonomous.partials.field-error', ['name' => 'trigger_type', 'active' => $evalErr])
                    </div>
                    <div>
                        <label class="{{ $label }}" for="eval-device">Device</label>
                        <select id="eval-device" name="device_id" class="{{ $field }}">
                            <option value="">Select device</option>
                            @foreach($devices as $device)
                                <option value="{{ $device->id }}" translate="no">{{ $device->hostname }}</option>
                            @endforeach
                        </select>
                        @include('admin.endpoint-intelligence.autonomous.partials.field-error', ['name' => 'device_id', 'active' => $evalErr])
                    </div>
                    <div>
                        <label class="{{ $label }}" for="eval-severity">Severity</label>
                        <select id="eval-severity" name="severity" class="{{ $field }}">
                            @foreach($severities as $severity)
                                <option value="{{ $severity }}" @selected($severity === 'high')>{{ ucfirst($severity) }}</option>
                            @endforeach
                        </select>
                        @include('admin.endpoint-intelligence.autonomous.partials.field-error', ['name' => 'severity', 'active' => $evalErr])
                    </div>
                </div>
                <button class="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-medium text-slate-700">Create Decision</button>
            </form>
        </article>

        <article class="min-w-0 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h3 class="text-lg font-semibold text-slate-900">Simulation Preview</h3>
            @if($preview)
                @php
                    $previewBlocked = (bool) data_get($preview, 'explanation.blocked', false);
                    $previewReason = (string) ($preview['failure_reason'] ?? '');
                @endphp
                <div class="mt-4 space-y-4">
                    @if($previewBlocked)
                        <div class="rounded-2xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900" role="status" data-preview-blocked>
                            <p class="font-semibold">Blocked by policy</p>
                            <p class="mt-1"><span>{{ $previewReason !== '' ? $previewReason : 'Action blocked by autonomous response policy.' }}</span> <span>DMS will not run the proposed action. A person has to investigate by hand.</span></p>
                        </div>
                    @elseif($previewReason !== '')
                        <div class="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" role="status" data-preview-note>
                            <p class="font-semibold">Stays a recommendation</p>
                            <p class="mt-1">{{ $previewReason }}</p>
                        </div>
                    @endif
                    <div class="rounded-2xl border border-slate-200 bg-slate-50 p-4">
                        <p class="text-xs tracking-[0.18em] text-slate-500 normal-case">Recommended Action</p>
                        <p class="mt-2 text-lg font-semibold text-slate-900">{{ \App\Support\EnumLabel::action($preview['recommended_action'] ?? null, 'manual_review') }}</p>
                    </div>
                    <div class="rounded-2xl border border-slate-200 bg-slate-50 p-4">
                        <p class="text-xs tracking-[0.18em] text-slate-500 normal-case">Mode / Status</p>
                        <p class="mt-2 text-sm text-slate-700"><span>{{ \App\Support\EnumLabel::words($preview['decision_mode'] ?? '') }}</span> · <span data-preview-status>{{ $previewBlocked ? 'Blocked by policy' : \App\Support\AutonomyLabels::status($preview['status'] ?? '') }}</span></p>
                    </div>
                    <div class="rounded-2xl border border-slate-200 bg-slate-50 p-4">
                        <p class="text-xs tracking-[0.18em] text-slate-500 normal-case">Rationale</p>
                        @include('admin.endpoint-intelligence.autonomous.partials.rationale', ['text' => (string) ($preview['rationale'] ?? '')])
                    </div>
                    <div class="rounded-2xl border border-slate-200 bg-slate-50 p-4">
                        <p class="text-xs tracking-[0.18em] text-slate-500 normal-case">Technical data (JSON)</p>
                        <pre class="mt-2 max-h-96 max-w-full overflow-auto whitespace-pre-wrap break-all text-xs text-slate-600">{{ json_encode($preview, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                    </div>
                </div>
            @else
                <p class="mt-4 rounded-2xl border border-dashed border-slate-300 bg-slate-50 px-4 py-10 text-center text-sm text-slate-500">Run a simulation to preview the selected action, confidence, and execution mode.</p>
            @endif
        </article>
    </section>
</x-admin-layout>
