<x-admin-layout title="Enroll Devices" heading="Enroll Devices">
    @php
        $status = (string) session('status', '');
        $agentPage = route('admin.agent');
        $generateInstallJsonUrl = route('admin.agent.releases.generate-json');
    @endphp

<div class="enroll-shell space-y-5">
    <x-ui.page-header title="Enroll Devices" description="Add new PCs" help="Bring a new device under management with a one-click install script or an enrollment token." icon="monitor-up" />
    @include('admin.partials.trust-root-warning')
    <x-ui.hero :tone="$activeRelease ? 'accent' : 'warning'" icon="monitor-up" eyebrow="Windows 10, Windows 11 and Windows Server" title="Add a computer to DMS" text="Run one command on the computer and it enrolls itself. It shows up under Devices within a few minutes." data-enroll-hero>
        <div class="flex flex-wrap items-center gap-2">
            @if($activeRelease)
                <x-ui.badge tone="success" icon="circle-check" label="Installer ready" />
            @else
                <x-ui.badge tone="warning" icon="triangle-alert" label="No active release" />
                <x-ui.button variant="secondary" icon="download" :href="$agentPage">Open Agent Delivery</x-ui.button>
            @endif
            <x-ui.button variant="ghost" icon="monitor" :href="route('admin.devices')">All devices</x-ui.button>
        </div>
    </x-ui.hero>

    @if (! empty($fromNetwork))
        <div class="rounded-2xl border border-sky-200 bg-sky-50 p-4 text-sm text-sky-950" data-enroll-from-network role="note">
            <p class="font-semibold">Enrolling <span class="font-mono">{{ $fromNetwork['ip'] }}</span>@if ($fromNetwork['mac']) (MAC <span class="font-mono">{{ $fromNetwork['mac'] }}</span>)@endif, found by network discovery.</p>
            <ol class="mt-2 list-decimal space-y-1 pl-5">
                <li>Nothing has been sent to that device. DMS cannot push the agent onto a computer that does not run it yet.</li>
                <li>Create the install command below.</li>
                <li>On that computer (in person or over remote desktop), open PowerShell <strong>as administrator</strong> and paste the command. It must be Windows 10/11 or Windows Server.</li>
                <li>Within a few minutes it appears under Devices, and at the next network discovery it moves from Unknown to Enrolled.</li>
            </ol>
            <p class="mt-2 text-xs">Not a Windows PC (a printer, camera, NAS...)? Go back to <a class="underline" href="{{ route('admin.network.unknown') }}">Unknown devices</a> and choose Ignore or Create asset instead.</p>
        </div>
    @endif

    <section class="enroll-card overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">

        <div class="px-5 pt-3"></div>

        <div class="grid gap-0 p-5 lg:grid-cols-12">
            <div class="lg:col-span-7 lg:pr-5">
                <div class="mb-3 flex items-center gap-2 border-b border-slate-200 text-sm">
                    <button type="button" data-enroll-tab-btn="browser" class="rounded-t-lg border border-b-0 border-slate-300 bg-sky-50 px-3 py-2 font-medium text-sky-700">Browser Based Enrollment</button>
                    <button type="button" data-enroll-tab-btn="agent" class="rounded-t-lg border border-b-0 border-slate-300 bg-white px-3 py-2 text-slate-500">Agent Based Enrollment</button>
                </div>

                <div data-enroll-tab-panel="browser" class="enroll-pane rounded-xl border border-slate-200 bg-slate-50/40 p-5">
                    <div class="mb-4">
                        <p class="font-semibold text-slate-900">Browser Based Enrollment</p>
                        <p class="mt-1 text-sm text-slate-700">Click the button below to generate a fresh token and open the PowerShell install script.</p>
                    </div>

                    <div class="enroll-feature-panel rounded-2xl border px-5 py-5 text-sm" style="border-color:var(--ds-border);background:var(--ds-surface)">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <p class="ds-hero__eyebrow">One-Click Windows Installer</p>
                                <h4 class="text-lg font-semibold">PowerShell Install Script</h4>
                                <p class="mt-1 text-xs ds-help">Generates a fresh enrollment token, then opens the install script.</p>
                            </div>
                            <div class="flex flex-col items-end gap-1.5 text-xs">
                                @if($activeRelease)
                                    <x-ui.badge tone="success" icon="circle-check"><span>Active release:</span> <span translate="no">{{ $activeRelease->file_name }}</span></x-ui.badge>
                                @else
                                    <x-ui.badge tone="warning" icon="triangle-alert"><span>Active release:</span> <span>None</span></x-ui.badge>
                                @endif
                                <x-ui.badge tone="neutral" icon="scroll-text" label="Mode: Script" />
                            </div>
                        </div>

                        <ol class="ds-steps mt-4">
                            <x-ui.step :number="1" state="current" title="Prepare token">A fresh token is generated for this install session.</x-ui.step>
                            <x-ui.step :number="2" title="Launch installer">Downloads the installer and requests admin approval.</x-ui.step>
                            <x-ui.step :number="3" title="Verify enrollment">Device appears in the Devices list automatically.</x-ui.step>
                        </ol>
@php $plainHttpServer = str_starts_with(strtolower((string) $defaultApiBase), 'http://'); @endphp
                        @if($plainHttpServer)
                            <div class="mt-3 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900" data-plain-http-notice>
                                <strong>The server address is plain HTTP.</strong> The DMS agent refuses plain HTTP so commands and tokens are never sent unencrypted.
                                Use an https:// address (Settings &gt; Certificates and trust). For a test lab only, tick the box below: the installer then allows HTTP on that PC and the dashboard flags it.
                            </div>
                            <label class="mt-2 flex items-center gap-2 text-xs font-medium text-amber-900">
                                <input type="checkbox" id="lab-allow-http-oneclick" value="1" />
                                Lab only: allow plain HTTP (commands and tokens are not encrypted on the network)
                            </label>
                        @endif
                        <div class="mt-4 flex flex-wrap gap-2">
                            @if($activeRelease)
                                <button
                                    type="button"
                                    id="browser-one-click-install"
                                    data-release-id="{{ $activeRelease->id }}"
                                    data-api-base-url="{{ $defaultApiBase }}"
                                    data-public-base-url="{{ $defaultPublicBase }}"
                                    class="ds-btn ds-btn--primary"
                                >
                                    One-Click Install Agent
                                </button>
                            @else
                                <span class="text-xs text-amber-700">No active release found. Activate a release in Agent Delivery first.</span>
                            @endif
                            <a href="{{ $agentPage }}" class="ds-btn ds-btn--secondary">Open Agent Delivery</a>
                        </div>
                        <div id="browser-one-click-status" class="mt-3 hidden rounded-lg border px-3 py-2 text-xs"></div>
                    </div>
                </div>

                <div data-enroll-tab-panel="agent" class="enroll-pane hidden rounded-xl border border-slate-200 bg-slate-50/40 p-5">
                    <p class="mb-3 font-semibold text-slate-900">Windows 10 & above, Windows 7 & 8.1</p>
                    <ol class="list-decimal space-y-2 pl-5 text-sm text-slate-700">
                        <li>Open <a href="{{ $agentPage }}" class="text-sky-700 underline">Agent Delivery</a> and prepare or activate an agent release.</li>
                        <li>Generate an enrollment token from the right panel.</li>
                        <li>Run the installer script on the target Windows device in PowerShell (Run as Administrator).</li>
                        <li>Use the Enrollment URL and Enrollment Code provided in the generated installer output.</li>
                        <li>Complete enrollment and verify device appears in <a href="{{ route('admin.devices') }}" class="text-sky-700 underline">Devices</a>.</li>
                    </ol>

                    <div class="mt-6">
                        <button type="submit" form="generate-install-script-form" class="ds-btn ds-btn--primary">Generate Install Script</button>
                    </div>

                    <div class="enroll-side-panel mt-8 rounded-lg border border-slate-200 bg-white p-4">
                        <p class="font-semibold text-slate-900">Start Managing</p>
                        <p class="mt-1 text-sm text-slate-700">After enrollment, assign policies and packages from Policy Center and Application Management.</p>
                    </div>
                </div>
            </div>

            <div class="border-t border-slate-200 pt-5 lg:col-span-5 lg:border-l lg:border-t-0 lg:pl-5 lg:pt-0">
                <div class="space-y-4">
                    <div class="enroll-side-panel rounded-xl border border-slate-200 bg-slate-50/40 p-4">
                        <h4 class="mb-3 font-semibold text-slate-900">Generate Client Installer Link</h4>
                        @if($releases->isEmpty())
                            {{-- Without a release the form had an empty list and the button did nothing visible (GUI test). --}}
                            <div class="mb-3 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                                No agent release exists yet. Build or upload one in <a href="{{ route('admin.agent') }}" class="font-medium underline">Agent delivery</a>, make it active, then come back here.
                            </div>
                        @endif
                        @error('agent_generate')
                            <div class="mb-3 rounded-lg border border-red-300 bg-red-50 px-3 py-2 text-xs text-red-700">{{ $message }}</div>
                        @enderror
                        <form id="generate-install-script-form" method="POST" action="{{ route('admin.agent.releases.generate') }}" class="space-y-3">
                            @csrf
                            <div>
                                <label class="ds-label mb-1 block">Release</label>
                                <select name="release_id" required class="ds-input">
                                    @foreach($releases as $release)
                                        <option value="{{ $release->id }}" @selected($activeRelease && $activeRelease->id === $release->id)>
                                            {{ $release->version }} ({{ $release->file_name }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="ds-label mb-1 block">Expires (Hours)</label>
                                <input name="expires_hours" type="number" min="1" max="168" value="24" class="ds-input" />
                            </div>
                            <div>
                                <label class="ds-label mb-1 block">API Base URL</label>
                                <input name="api_base_url" value="{{ old('api_base_url', $defaultApiBase) }}" class="ds-input" />
                            </div>
                            <div>
                                <label class="ds-label mb-1 block">Public Base URL</label>
                                <input name="public_base_url" value="{{ old('public_base_url', $defaultPublicBase) }}" class="ds-input" />
                            </div>
                            <label class="flex items-start gap-2 text-xs text-slate-600">
                                <input type="checkbox" name="lab_allow_http" value="1" class="mt-0.5" @checked(old('lab_allow_http')) />
                                <span><strong>Lab only: allow plain HTTP.</strong> Needed only when the address above starts with http://. Commands and tokens are then not encrypted on the network; the dashboard flags such devices.</span>
                            </label>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </section>

        @if($generated)
        <section class="enroll-success-panel mt-5 rounded-2xl border border-emerald-300 bg-emerald-50 p-5 shadow-sm">
            <h3 class="font-semibold text-emerald-900">Installer Ready</h3>
            <p class="mt-1 text-sm text-emerald-800">The install bundle has been prepared. Paste the PowerShell command into the target PC, or use the CMD launcher if you need Command Prompt.</p>
            <div class="mt-4 space-y-4">
                @include('admin.partials.certificate-coverage-warning', ['problem' => $generated['certificate_warning'] ?? null])
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wide text-emerald-900">PowerShell Script To Paste</p>
                    <textarea id="agent-enrollment-powershell" readonly class="mt-1 min-h-24 w-full rounded-lg border border-emerald-200 bg-white px-3 py-2 text-xs font-mono text-slate-800">{{ $generated['copy_command'] ?? $generated['script_url'] }}</textarea>
                    <div class="mt-2 flex flex-wrap items-center gap-2">
                        <button type="button" data-copy-target="agent-enrollment-powershell" class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-medium text-white">Copy PowerShell</button>
                        @if(!empty($generated['script_url']))
                            <a href="{{ $generated['script_url'] }}" target="_blank" rel="noopener" class="rounded-lg border border-emerald-300 bg-white px-4 py-2 text-sm font-medium text-emerald-800">Open `.ps1` Script</a>
                        @endif
                    </div>
                </div>
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wide text-emerald-900">Command Prompt Launcher</p>
                    <div class="mt-1 flex flex-wrap items-center gap-2">
                        @if(!empty($generated['launcher_url']))
                            <a href="{{ $generated['launcher_url'] }}" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white">Download `install-dms-agent.cmd`</a>
                        @endif
                        @if(!empty($generated['download_url']))
                            <a href="{{ $generated['download_url'] }}" class="rounded-lg border border-emerald-300 bg-white px-4 py-2 text-sm font-medium text-emerald-800">Download Agent Package</a>
                        @endif
                    </div>
                    @if(!empty($generated['cmd_script']))
                        <textarea id="agent-enrollment-cmd" readonly class="mt-3 min-h-28 w-full rounded-lg border border-emerald-200 bg-white px-3 py-2 text-xs font-mono text-slate-800">{{ $generated['cmd_script'] }}</textarea>
                        <div class="mt-2 flex flex-wrap items-center gap-2">
                            <button type="button" data-copy-target="agent-enrollment-cmd" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white">Copy CMD Script</button>
                        </div>
                    @endif
                </div>
            </div>
            <div class="mt-4 rounded-lg border border-emerald-200 bg-white px-4 py-3 text-xs text-emerald-900">
                Run the PowerShell command in an elevated PowerShell window, or download the `.cmd` file and run it as Administrator on the target Windows device.
            </div>
        </section>
    @endif

    <x-ui.card class="enroll-table-panel mt-5" title="Recent Enrollment Tokens" icon="key-round" description="Latest 5 generated tokens." flush>
        <div class="ds-table-wrap">
            <table class="ds-table">
                <thead>
                    <tr>
                        <th>Token ID</th>
                        <th>Created</th>
                        <th>Expires</th>
                        <th>Status</th>
                        <th>Used By Device</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($recent_tokens as $token)
                        @php
                            $isExpired = $token->expires_at && $token->expires_at->isPast();
                            $isUsed = !empty($token->used_by_device_id);
                        @endphp
                        <tr>
                            <td class="font-mono text-xs" translate="no">{{ $token->id }}</td>
                            <td class="text-xs" translate="no">{{ $token->created_at?->isoFormat('YYYY-MM-DD HH:mm') }}</td>
                            <td class="text-xs" translate="no">{{ $token->expires_at?->isoFormat('YYYY-MM-DD HH:mm') }}</td>
                            <td>
                                @if($isUsed)
                                    <x-ui.badge tone="success" icon="circle-check" label="Used" />
                                @elseif($isExpired)
                                    <x-ui.badge tone="danger" icon="circle-x" label="Expired" />
                                @else
                                    <x-ui.badge tone="info" icon="clock" label="active" />
                                @endif
                            </td>
                            <td class="text-xs" translate="no">{{ $token->used_by_device_id ?: '-' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" style="padding:0">
                                <x-ui.empty icon="key-round" title="No enrollment tokens created yet." text="A token is created each time you generate an install script above." />
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-ui.card>

    <script>
        (function () {
            const tabButtons = Array.from(document.querySelectorAll('[data-enroll-tab-btn]'));
            const tabPanels = Array.from(document.querySelectorAll('[data-enroll-tab-panel]'));
            function activateTab(name) {
                tabButtons.forEach(function (btn) {
                    const active = btn.getAttribute('data-enroll-tab-btn') === name;
                    btn.classList.toggle('bg-sky-50', active);
                    btn.classList.toggle('text-sky-700', active);
                    btn.classList.toggle('font-medium', active);
                    btn.classList.toggle('bg-white', !active);
                    btn.classList.toggle('text-slate-500', !active);
                });
                tabPanels.forEach(function (panel) {
                    panel.classList.toggle('hidden', panel.getAttribute('data-enroll-tab-panel') !== name);
                });
            }
            tabButtons.forEach(function (btn) {
                btn.addEventListener('click', function () {
                    activateTab(btn.getAttribute('data-enroll-tab-btn'));
                });
            });
            activateTab('browser');

            const oneClickBtn = document.getElementById('browser-one-click-install');
            const oneClickStatus = document.getElementById('browser-one-click-status');
            if (oneClickBtn && oneClickStatus) {
                oneClickBtn.addEventListener('click', async function () {
                        const installMode = 'silent';
                    oneClickBtn.disabled = true;
                    oneClickBtn.textContent = 'Preparing...';
                    oneClickStatus.className = 'mt-3 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-700';
                        oneClickStatus.textContent = 'Preparing install bundle...';
                    oneClickStatus.classList.remove('hidden');

                    try {
                        const response = await fetch(@json($generateInstallJsonUrl), {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': @json(csrf_token())
                            },
                            body: JSON.stringify({
                                release_id: oneClickBtn.getAttribute('data-release-id'),
                                expires_hours: 87600,
                                api_base_url: oneClickBtn.getAttribute('data-api-base-url'),
                                public_base_url: oneClickBtn.getAttribute('data-public-base-url'),
                                install_mode: installMode,
                                lab_allow_http: !!(document.getElementById('lab-allow-http-oneclick') || {}).checked
                            })
                        });
                        const data = await response.json().catch(function () { return {}; });

                        if (!response.ok) {
                            oneClickStatus.className = 'mt-3 rounded-lg border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-700';
                            oneClickStatus.textContent = data.message || 'Unable to prepare installer.';
                            return;
                        }

                        const bundle = data.bundle || {};
                        oneClickStatus.className = 'mt-3 rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-2 text-xs text-emerald-800';
                        oneClickStatus.textContent = 'Installer ready. Opening install script...';
                        if (bundle.certificate_warning && bundle.certificate_warning.host) {
                            oneClickStatus.className = 'mt-3 rounded-lg border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-700';
                            oneClickStatus.textContent = 'The server certificate does not cover ' + bundle.certificate_warning.host
                                + ': PCs would refuse the server. Add it under Settings > Certificates and trust, then try again.';
                        }
                        if (bundle.launcher_url || bundle.script_url) {
                            window.open(bundle.launcher_url || bundle.script_url, '_blank', 'noopener');
                        }
                    } catch (err) {
                        oneClickStatus.className = 'mt-3 rounded-lg border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-700';
                        oneClickStatus.textContent = 'Request failed while preparing the installer.';
                    } finally {
                        oneClickBtn.disabled = false;
                        oneClickBtn.textContent = 'One-Click Install Agent';
                    }
                });
            }

            Array.from(document.querySelectorAll('[data-copy-target]')).forEach(function (btn) {
                btn.addEventListener('click', async function () {
                    const targetId = btn.getAttribute('data-copy-target');
                    const target = targetId ? document.getElementById(targetId) : null;
                    if (!target) {
                        return;
                    }

                    try {
                        await navigator.clipboard.writeText(target.value || target.textContent || '');
                        const original = btn.textContent;
                        btn.textContent = 'Copied';
                        setTimeout(function () {
                            btn.textContent = original;
                        }, 1500);
                    } catch (err) {
                        target.focus();
                        target.select();
                    }
                });
            });

        })();
    </script>
</div>
</x-admin-layout>
