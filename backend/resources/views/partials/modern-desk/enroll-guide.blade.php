{{--
    Modern view, Enroll devices: "Launch pad", a guided installer. Pick the device (a big glass picker), pick the way (a segmented control),
    then the installer link settings and the one-click button; the install command, the tokens and every warning sit in the same flow.
    Included by admin/enroll-devices.blade.php, so it reads that view's $fromNetwork, $releases, $activeRelease, $generated, $recent_tokens,
    $defaultApiBase, $defaultPublicBase, $agentPage and $generateInstallJsonUrl. No new queries. It replaces the classic card, the installer
    result, the token table and the alerts (data-enroll-classic) in the modern view only (.mu-only); same routes, same field names.
--}}
@php
    $muTrustMissing = app(\App\Services\Trust\TrustRootService::class)->active() === null;
    $muPlainHttp = str_starts_with(strtolower((string) $defaultApiBase), 'http://');
    $muIsAdmin = (bool) auth()->user()?->hasPermission('platform.admin');
    $muOs = [
        ['windows', 'Windows', 'M2 4.5 11 3v8H2v-6.5Zm10 6.5V2.9l10-1.4V11H12ZM2 13h9v8l-9-1.3V13Zm10 0h10v10.5L12 22v-9Z', true],
        ['macos', 'macOS', 'M14.5 7.5c.8-1 1.2-2.2 1.1-3.5-1.2.1-2.4.7-3.2 1.7-.7.8-1.2 2-1 3.2 1.2.1 2.3-.5 3.1-1.4ZM18 12.5c0 3.6-2.4 7.3-4.8 7.3-1.1 0-1.8-.6-2.9-.6-1.1 0-1.9.6-3 .6-2.4 0-4.8-3.6-4.8-7.2 0-2.8 1.8-4.6 3.6-4.6 1.1 0 2 .7 3 .7.9 0 2-.8 3.3-.8 1.2 0 2.2.5 2.9 1.4-2.6 1.4-2.3 4.9.7 6.1-.3.9-.7 1.8-1 2.1', false],
        ['linux', 'Linux', 'M12 3v4M7.5 5l2 2M16.5 5l-2 2M4 10h16v3a8 8 0 0 1-16 0v-3ZM9 18h6', false],
        ['ios', 'iPad & iPhone', 'M9 2.5h6a2 2 0 0 1 2 2v15a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2v-15a2 2 0 0 1 2-2ZM10 5h4M11 18h2', false],
        ['android', 'Any Android Device', 'M7 8a5 5 0 0 1 10 0v8a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2V8ZM9 5 7 3M15 5l2-2M9 12h.01M15 12h.01', false],
    ];
@endphp

<section class="mu-only mu-desk-enroll" data-mu-desk="enroll" data-method="browser" data-os="windows" aria-label="Enroll devices">
    {{-- Warnings: what blocks or weakens an install, before anything else --}}
    @if ($muTrustMissing)
        <div class="mu-en-alert mu-en-alert--bad" role="alert" data-mu-trust-root>
            <span class="mu-en-alert__mark" aria-hidden="true"></span>
            <div>
                <p class="mu-en-alert__title">No agent trust root exists on this server.</p>
                <p>Installers cannot be built now: an agent installed without the trust root refuses every command (E_SIG_UNKNOWN_KID) and can never run a job. Create the trust root first, then build the installer.</p>
                @if ($muIsAdmin)
                    <a class="mu-en-alert__link" href="{{ route('admin.settings.certificates.index') }}#trust-root">Create the agent trust root</a>
                @else
                    <p>Ask a platform administrator to create it in Settings, Certificates and trust.</p>
                @endif
            </div>
        </div>
    @endif

    @if (! empty($fromNetwork))
        <div class="mu-en-alert mu-en-alert--note" role="note" data-mu-from-network>
            <span class="mu-en-alert__mark" aria-hidden="true"></span>
            <div>
                <p class="mu-en-alert__title">Enrolling <span class="mu-en-mono" translate="no">{{ $fromNetwork['ip'] }}</span>@if ($fromNetwork['mac']) (MAC <span class="mu-en-mono" translate="no">{{ $fromNetwork['mac'] }}</span>)@endif, found by network discovery.</p>
                <ol>
                    <li>Nothing has been sent to that device. DMS cannot push the agent onto a computer that does not run it yet.</li>
                    <li>Create the install command below.</li>
                    <li>On that computer (in person or over remote desktop), open PowerShell <strong>as administrator</strong> and paste the command. It must be Windows 10/11 or Windows Server.</li>
                    <li>Within a few minutes it appears under Devices, and at the next network discovery it moves from Unknown to Enrolled.</li>
                </ol>
                <p>Not a Windows PC (a printer, camera, NAS...)? Go back to <a class="mu-en-alert__link" href="{{ route('admin.network.unknown') }}">Unknown devices</a> and choose Ignore or Create asset instead.</p>
            </div>
        </div>
    @endif

    <div class="mu-en-grid">
        <div class="mu-en-main">
            {{-- Step 1: the device --}}
            <section class="mu-en-panel mu-lg" style="--n: 0" aria-labelledby="mu-en-h1">
                <h2 class="mu-en-h" id="mu-en-h1"><span class="mu-en-num" aria-hidden="true">1</span> <span>Choose the device</span></h2>
                <div class="mu-en-os" role="radiogroup" aria-labelledby="mu-en-h1">
                    @foreach ($muOs as [$muKey, $muLabel, $muPath, $muOn])
                        <button type="button" class="mu-en-os__tile" role="radio" aria-checked="{{ $muOn ? 'true' : 'false' }}" data-mu-en-os="{{ $muKey }}" style="--i: {{ $loop->index }}">
                            <svg viewBox="0 0 24 24" width="30" height="30" aria-hidden="true" focusable="false" @if ($muKey === 'windows') fill="currentColor" @else fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" @endif><path d="{{ $muPath }}" /></svg>
                            <span>{{ $muLabel }}</span>
                        </button>
                    @endforeach
                </div>
                <p class="mu-en-oshint" data-mu-en-oshint hidden role="status">DMS installs its agent on Windows PCs. This kind of device cannot be enrolled from here yet.</p>
            </section>

            {{-- Step 2: the way --}}
            <section class="mu-en-panel mu-lg" style="--n: 1" aria-labelledby="mu-en-h2" data-mu-en-flow>
                <h2 class="mu-en-h" id="mu-en-h2"><span class="mu-en-num" aria-hidden="true">2</span> <span>Choose how to enroll</span></h2>
                <div class="mu-en-seg" role="tablist" aria-labelledby="mu-en-h2">
                    <span class="mu-en-seg__thumb" aria-hidden="true"></span>
                    <button type="button" role="tab" id="mu-en-tab-browser" aria-selected="true" aria-controls="mu-en-pane-browser" data-mu-en-method="browser">Browser based enrollment</button>
                    <button type="button" role="tab" id="mu-en-tab-agent" aria-selected="false" aria-controls="mu-en-pane-agent" data-mu-en-method="agent">Agent Based Enrollment</button>
                </div>

                <div class="mu-en-pane" id="mu-en-pane-browser" role="tabpanel" aria-labelledby="mu-en-tab-browser" data-mu-en-pane="browser">
                    <p class="mu-en-lead">Click the button below to generate a fresh token and open the PowerShell install script.</p>
                    <div class="mu-en-hero">
                        <div class="mu-en-hero__top">
                            <div>
                                <p class="mu-en-eyebrow"><span class="mu-en-ping" aria-hidden="true"></span> One-Click Windows Installer</p>
                                <h3>PowerShell Install Script</h3>
                                <p class="mu-en-sub">Generates a fresh enrollment token, then opens the install script.</p>
                            </div>
                            <div class="mu-en-chips">
                                <span class="mu-en-chip">Active release: <strong translate="no">{{ $activeRelease?->file_name ?? 'None' }}</strong></span>
                                <span class="mu-en-chip">Mode: Script</span>
                            </div>
                        </div>

                        <ol class="mu-en-steps" data-mu-en-steps data-phase="0">
                            <li><span class="mu-en-steps__dot"></span><div><p class="mu-en-steps__k">Step 1</p><p class="mu-en-steps__t">Prepare token</p><p class="mu-en-steps__d">A fresh token is generated for this install session.</p></div></li>
                            <li><span class="mu-en-steps__dot"></span><div><p class="mu-en-steps__k">Step 2</p><p class="mu-en-steps__t">Launch installer</p><p class="mu-en-steps__d">Downloads the installer and requests admin approval.</p></div></li>
                            <li><span class="mu-en-steps__dot"></span><div><p class="mu-en-steps__k">Step 3</p><p class="mu-en-steps__t">Verify enrollment</p><p class="mu-en-steps__d">Device appears in the Devices list automatically.</p></div></li>
                        </ol>

                        @if ($muPlainHttp)
                            <div class="mu-en-alert mu-en-alert--warn" data-mu-plain-http>
                                <span class="mu-en-alert__mark" aria-hidden="true"></span>
                                <p><strong>The server address is plain HTTP.</strong> The DMS agent refuses plain HTTP so commands and tokens are never sent unencrypted.
                                Use an https:// address (Settings &gt; Certificates and trust). For a test lab only, tick the box below: the installer then allows HTTP on that PC and the dashboard flags it.</p>
                            </div>
                            <label class="mu-en-switch mu-en-switch--row">
                                <input type="checkbox" id="mu-lab-allow-http-oneclick" value="1" />
                                <span class="mu-en-switch__ui" aria-hidden="true"></span>
                                <span>Lab only: allow plain HTTP (commands and tokens are not encrypted on the network)</span>
                            </label>
                        @endif

                        <div class="mu-en-actions">
                            @if ($activeRelease)
                                <button type="button" class="mu-en-btn mu-en-btn--primary" id="mu-one-click-install" data-release-id="{{ $activeRelease->id }}" data-api-base-url="{{ $defaultApiBase }}" data-public-base-url="{{ $defaultPublicBase }}"><x-icon name="download" :size="17" /> <span data-mu-en-oneclick-label>One-Click Install Agent</span></button>
                            @else
                                <span class="mu-en-nolive">No active release found. Activate a release in Agent Delivery first.</span>
                            @endif
                            <a href="{{ $agentPage }}" class="mu-en-btn">Open agent delivery</a>
                        </div>
                        <p id="mu-one-click-status" class="mu-en-status" role="status" aria-live="polite" hidden></p>
                    </div>
                </div>

                <div class="mu-en-pane" id="mu-en-pane-agent" role="tabpanel" aria-labelledby="mu-en-tab-agent" data-mu-en-pane="agent" hidden>
                    <p class="mu-en-lead">Windows 10 &amp; above, Windows 7 &amp; 8.1</p>
                    <ol class="mu-en-list">
                        <li><span class="mu-en-list__n">1</span><span>Open <a href="{{ $agentPage }}">Agent Delivery</a> and prepare or activate an agent release.</span></li>
                        <li><span class="mu-en-list__n">2</span><span>Generate an enrollment token from the right panel.</span></li>
                        <li><span class="mu-en-list__n">3</span><span>Run the installer script on the target Windows device in PowerShell (Run as Administrator).</span></li>
                        <li><span class="mu-en-list__n">4</span><span>Use the Enrollment URL and Enrollment Code provided in the generated installer output.</span></li>
                        <li><span class="mu-en-list__n">5</span><span>Complete enrollment and verify device appears in <a href="{{ route('admin.devices') }}">Devices</a>.</span></li>
                    </ol>
                    <div class="mu-en-actions"><button type="submit" form="mu-generate-install-script-form" class="mu-en-btn mu-en-btn--primary"><x-icon name="terminal" :size="17" /> <span>Generate Install Script</span></button></div>
                    <div class="mu-en-note"><p class="mu-en-note__t">Start Managing</p><p>After enrollment, assign policies and packages from Policy Center and Application Management.</p></div>
                </div>
            </section>
        </div>

        {{-- Step 3: the installer link settings --}}
        <aside class="mu-en-side">
            <section class="mu-en-panel mu-lg" style="--n: 2" aria-labelledby="mu-en-h3">
                <h2 class="mu-en-h" id="mu-en-h3"><span class="mu-en-num" aria-hidden="true">3</span> <span>Generate client installer link</span></h2>
                @if ($releases->isEmpty())
                    <div class="mu-en-alert mu-en-alert--warn">
                        <span class="mu-en-alert__mark" aria-hidden="true"></span>
                        <p>No agent release exists yet. Build or upload one in <a class="mu-en-alert__link" href="{{ $agentPage }}">Agent delivery</a>, make it active, then come back here.</p>
                    </div>
                @endif
                @error('agent_generate')
                    <div class="mu-en-alert mu-en-alert--bad" role="alert"><span class="mu-en-alert__mark" aria-hidden="true"></span><p>{{ $message }}</p></div>
                @enderror
                <form id="mu-generate-install-script-form" method="POST" action="{{ route('admin.agent.releases.generate') }}" class="mu-en-form">
                    @csrf
                    <div class="mu-en-group">
                        <label class="mu-en-row"><span>Release</span>
                            <select name="release_id" required>
                                @foreach ($releases as $release)
                                    <option value="{{ $release->id }}" @selected($activeRelease && $activeRelease->id === $release->id)>{{ $release->version }} ({{ $release->file_name }})</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="mu-en-row"><span>Expires (Hours)</span>
                            <input name="expires_hours" type="number" min="1" max="168" value="24" inputmode="numeric" />
                        </label>
                        <label class="mu-en-row mu-en-row--stack"><span>API Base URL</span>
                            <input name="api_base_url" value="{{ old('api_base_url', $defaultApiBase) }}" autocomplete="off" spellcheck="false" />
                        </label>
                        <label class="mu-en-row mu-en-row--stack"><span>Public Base URL</span>
                            <input name="public_base_url" value="{{ old('public_base_url', $defaultPublicBase) }}" autocomplete="off" spellcheck="false" />
                        </label>
                        <label class="mu-en-row mu-en-switch">
                            <span class="mu-en-switch__text"><strong>Lab only: allow plain HTTP.</strong> Needed only when the address above starts with http://. Commands and tokens are then not encrypted on the network; the dashboard flags such devices.</span>
                            <input type="checkbox" name="lab_allow_http" value="1" @checked(old('lab_allow_http')) />
                            <span class="mu-en-switch__ui" aria-hidden="true"></span>
                        </label>
                    </div>
                    <button type="submit" class="mu-en-btn mu-en-btn--primary mu-en-btn--block"><x-icon name="terminal" :size="17" /> <span>Generate Install Script</span></button>
                </form>
            </section>
        </aside>
    </div>

    {{-- The generated installer --}}
    @if ($generated)
        <section class="mu-en-panel mu-lg mu-en-ready" id="mu-en-ready" aria-labelledby="mu-en-ready-h" data-mu-en-ready>
            <h2 class="mu-en-h" id="mu-en-ready-h"><span class="mu-en-okmark" aria-hidden="true"></span> <span>Installer Ready</span></h2>
            <p class="mu-en-lead">The install bundle has been prepared. Paste the PowerShell command into the target PC, or use the CMD launcher if you need Command Prompt.</p>
            @if (! empty($generated['certificate_warning']['host']))
                <div class="mu-en-alert mu-en-alert--bad" role="alert" data-mu-certificate-warning>
                    <span class="mu-en-alert__mark" aria-hidden="true"></span>
                    <div>
                        <p class="mu-en-alert__title">The server certificate does not cover this address:</p>
                        <p><span translate="no" class="mu-en-mono">{{ $generated['certificate_warning']['host'] }}</span></p>
                        <p>Certificate covers:</p>
                        <p><span translate="no" class="mu-en-mono">{{ implode(', ', $generated['certificate_warning']['covered'] ?? []) }}</span></p>
                        <p>The agent refuses a certificate for another address: PCs would install it and never connect.</p>
                        <p>Fix: Settings > Certificates and trust, issue the server certificate again with this address added, run dmsctl reload-proxy on the server, then generate the command again.</p>
                    </div>
                </div>
            @endif
            <div class="mu-en-code">
                <p class="mu-en-eyebrow">PowerShell Script To Paste</p>
                <textarea id="mu-agent-enrollment-powershell" readonly spellcheck="false" translate="no">{{ $generated['copy_command'] ?? $generated['script_url'] }}</textarea>
                <div class="mu-en-actions">
                    <button type="button" class="mu-en-btn mu-en-btn--primary" data-mu-copy="mu-agent-enrollment-powershell"><x-icon name="copy" :size="17" /> <span>Copy PowerShell</span></button>
                    @if (! empty($generated['script_url']))
                        <a href="{{ $generated['script_url'] }}" target="_blank" rel="noopener" class="mu-en-btn">Open `.ps1` Script</a>
                    @endif
                </div>
            </div>
            <div class="mu-en-code">
                <p class="mu-en-eyebrow">Command Prompt Launcher</p>
                <div class="mu-en-actions">
                    @if (! empty($generated['launcher_url']))
                        <a href="{{ $generated['launcher_url'] }}" class="mu-en-btn mu-en-btn--primary">Download `install-dms-agent.cmd`</a>
                    @endif
                    @if (! empty($generated['download_url']))
                        <a href="{{ $generated['download_url'] }}" class="mu-en-btn">Download Agent Package</a>
                    @endif
                </div>
                @if (! empty($generated['cmd_script']))
                    <textarea id="mu-agent-enrollment-cmd" readonly spellcheck="false" translate="no">{{ $generated['cmd_script'] }}</textarea>
                    <div class="mu-en-actions"><button type="button" class="mu-en-btn" data-mu-copy="mu-agent-enrollment-cmd"><x-icon name="copy" :size="17" /> <span>Copy CMD Script</span></button></div>
                @endif
            </div>
            <p class="mu-en-note">Run the PowerShell command in an elevated PowerShell window, or download the `.cmd` file and run it as Administrator on the target Windows device.</p>
        </section>
    @endif

    {{-- Recent tokens --}}
    <section class="mu-en-panel mu-lg" style="--n: 3" aria-labelledby="mu-en-tok-h">
        <div class="mu-en-tokhead">
            <h2 class="mu-en-h" id="mu-en-tok-h"><x-icon name="key-round" :size="19" /> <span>Recent Enrollment Tokens</span></h2>
            <p class="mu-en-sub">Latest 5 generated tokens.</p>
        </div>
        @forelse ($recent_tokens as $muToken)
            @php
                $muExpired = $muToken->expires_at && $muToken->expires_at->isPast();
                $muUsed = ! empty($muToken->used_by_device_id);
                $muState = $muUsed ? 'used' : ($muExpired ? 'expired' : 'active');
            @endphp
            <div class="mu-en-tok" data-state="{{ $muState }}" style="--i: {{ $loop->index }}">
                <span class="mu-en-tok__mark" aria-hidden="true"></span>
                <div class="mu-en-tok__main">
                    <p class="mu-en-mono" translate="no">{{ $muToken->id }}</p>
                    <p class="mu-en-sub"><span>Created</span> <span translate="no">{{ $muToken->created_at?->isoFormat('YYYY-MM-DD HH:mm') }}</span> &middot; <span>Expires</span> <span translate="no">{{ $muToken->expires_at?->isoFormat('YYYY-MM-DD HH:mm') }}</span></p>
                </div>
                <div class="mu-en-tok__side">
                    <span class="mu-en-pill">@if ($muUsed)Used @elseif ($muExpired)Expired @else active @endif</span>
                    @if ($muUsed)<p class="mu-en-sub"><span>Used By Device</span> <span class="mu-en-mono" translate="no">{{ $muToken->used_by_device_id }}</span></p>@endif
                </div>
            </div>
        @empty
            <p class="mu-en-empty">No enrollment tokens created yet.</p>
        @endforelse
    </section>

    {{-- Words the script shows, translated with the page --}}
    <div hidden data-mu-en-words>
        <span data-w="preparing">Preparing...</span>
        <span data-w="preparing_bundle">Preparing install bundle...</span>
        <span data-w="ready">Installer ready. Opening install script...</span>
        <span data-w="failed">Unable to prepare installer.</span>
        <span data-w="request_failed">Request failed while preparing the installer.</span>
        <span data-w="cert">The server certificate does not cover</span>
        <span data-w="cert_fix">PCs would refuse the server. Add it under Settings &gt; Certificates and trust, then try again.</span>
        <span data-w="copied">Copied</span>
        <span data-w="oneclick">One-Click Install Agent</span>
    </div>
</section>

<style>
    html[data-ui="modern"] [data-enroll-classic] { display: none !important; }

    html[data-ui="modern"] .mu-only.mu-desk-enroll { display: grid !important; gap: 18px; font-family: var(--lg-font); color: var(--lg-text); }
    html[data-ui="modern"] .mu-desk-enroll :is(h2, h3, p, ol, ul) { margin: 0; padding: 0; }
    html[data-ui="modern"] .mu-desk-enroll a:not(.mu-en-btn) { color: var(--lg-text); text-decoration: underline; text-underline-offset: 3px; text-decoration-color: rgba(255, 255, 255, .4); }
    html[data-ui="modern"] .mu-desk-enroll :focus-visible { outline: 2px solid #f5f5f7; outline-offset: 2px; }
    html[data-ui="modern"] .mu-desk-enroll .mu-en-mono { font-family: var(--mu-mono, ui-monospace, Menlo, Consolas, monospace); font-size: 12.5px; overflow-wrap: anywhere; }
    html[data-ui="modern"] .mu-desk-enroll .mu-en-sub { font-size: 13px; color: var(--lg-text-2); }

    @keyframes mu-en-rise { from { opacity: 0; transform: translateY(16px) scale(.985); } }
    @keyframes mu-en-fade { from { opacity: 0; } }

    {{-- Alerts: a glass bar with a status mark, the only color --}}
    html[data-ui="modern"] .mu-en-alert { --c: var(--lg-warn); display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 12px; align-items: start; padding: 14px 18px; border-radius: var(--lg-r-md); font-size: 13.5px; line-height: 1.5; color: var(--lg-text);
        background: var(--lg-fill), var(--lg-tint); -webkit-backdrop-filter: var(--lg-blur); backdrop-filter: var(--lg-blur); border: 1px solid var(--lg-border); box-shadow: var(--lg-edge), var(--lg-shadow); animation: mu-en-rise .6s var(--lg-spring) backwards; }
    html[data-ui="modern"] .mu-en-alert--bad { --c: var(--lg-bad); }
    html[data-ui="modern"] .mu-en-alert--note { --c: #d4d4d8; }
    html[data-ui="modern"] .mu-en-alert__mark { width: 10px; height: 10px; margin-top: 6px; border-radius: 50%; background: var(--c); box-shadow: 0 0 0 4px color-mix(in srgb, var(--c) 22%, transparent); }
    html[data-ui="modern"] .mu-en-alert--bad .mu-en-alert__mark { animation: mu-en-beat 2.4s ease-in-out infinite; }
    html[data-ui="modern"] .mu-en-alert__title { font-weight: 650; font-size: 14.5px; margin-bottom: 4px; }
    html[data-ui="modern"] .mu-en-alert p + p, html[data-ui="modern"] .mu-en-alert ol { margin-top: 6px; }
    html[data-ui="modern"] .mu-en-alert ol { padding-left: 20px; display: grid; gap: 4px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-en-alert :is(p, li) { color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-en-alert .mu-en-alert__title, html[data-ui="modern"] .mu-en-alert strong { color: var(--lg-text); }
    html[data-ui="modern"] .mu-en-alert__link { display: inline-block; margin-top: 6px; font-weight: 600; }
    @keyframes mu-en-beat { 50% { box-shadow: 0 0 0 8px color-mix(in srgb, var(--lg-bad) 0%, transparent); } }
    html[data-ui="modern"] .mu-en-hero .mu-en-alert { margin-top: 14px; background: rgba(255, 255, 255, .06); box-shadow: none; -webkit-backdrop-filter: none; backdrop-filter: none; }

    {{-- Layout --}}
    html[data-ui="modern"] .mu-en-grid { display: grid; grid-template-columns: minmax(0, 1fr) minmax(300px, 400px); gap: 18px; align-items: start; }
    html[data-ui="modern"] .mu-en-main { display: grid; gap: 18px; min-width: 0; }
    html[data-ui="modern"] .mu-en-side { position: sticky; top: 76px; min-width: 0; }
    html[data-ui="modern"] .mu-en-panel { display: grid; gap: 14px; padding: 20px 22px; border-radius: var(--lg-r-xl); min-width: 0; animation: mu-en-rise .7s var(--lg-spring) backwards; animation-delay: calc(.08s + var(--n, 0) * 90ms); }
    html[data-ui="modern"] .mu-en-h { display: flex; align-items: center; gap: 10px; font-size: 1.3rem; font-weight: 700; letter-spacing: -.02em; color: var(--lg-text); }
    html[data-ui="modern"] .mu-en-num { display: inline-grid; place-items: center; width: 28px; height: 28px; border-radius: 50%; font-size: 14px; font-weight: 700; color: var(--lg-on-light); background: var(--lg-control-on); flex: none; }
    html[data-ui="modern"] .mu-en-lead { font-size: 14.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-en-eyebrow { display: inline-flex; align-items: center; gap: 9px; font-size: 11.5px; font-weight: 600; letter-spacing: .12em; text-transform: uppercase; color: var(--lg-text-3); }

    {{-- Step 1: the device picker --}}
    html[data-ui="modern"] .mu-en-os { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 10px; }
    html[data-ui="modern"] .mu-en-os__tile { display: grid; justify-items: center; gap: 10px; padding: 18px 8px 14px; border-radius: var(--lg-r-lg); cursor: pointer; font: inherit; font-size: 13.5px; font-weight: 600; text-align: center; color: var(--lg-text-2);
        background: var(--lg-control); border: 1px solid transparent; box-shadow: inset 0 1px 0 rgba(255, 255, 255, .16); transition: transform .35s var(--lg-spring), background .25s, color .25s, border-color .25s; animation: mu-en-rise .6s var(--lg-spring) backwards; animation-delay: calc(.25s + var(--i, 0) * 60ms); }
    html[data-ui="modern"] .mu-en-os__tile:hover { transform: translateY(-3px); color: var(--lg-text); }
    html[data-ui="modern"] .mu-en-os__tile:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-en-os__tile[aria-checked="true"] { color: var(--lg-on-light); background: var(--lg-control-on); box-shadow: 0 10px 26px rgba(0, 0, 0, .28); transform: translateY(-2px); }
    html[data-ui="modern"] .mu-en-os__tile svg { transition: transform .4s var(--lg-spring); }
    html[data-ui="modern"] .mu-en-os__tile[aria-checked="true"] svg { transform: scale(1.12); }
    html[data-ui="modern"] .mu-desk-enroll .mu-en-oshint { padding: 12px 16px; border-radius: var(--lg-r-md); font-size: 13.5px; color: var(--lg-text); background: rgba(255, 255, 255, .08); border: 1px solid var(--lg-border); animation: mu-en-fade .3s; }
    html[data-ui="modern"] .mu-desk-enroll .mu-en-oshint[hidden] { display: none; }
    html[data-ui="modern"] .mu-desk-enroll[data-os-ok="0"] :is([data-mu-en-flow], .mu-en-side) { opacity: .4; pointer-events: none; filter: saturate(.6); }
    html[data-ui="modern"] .mu-en-flow, html[data-ui="modern"] [data-mu-en-flow], html[data-ui="modern"] .mu-en-side { transition: opacity .35s, filter .35s; }

    {{-- Step 2: segmented control with a sliding thumb --}}
    html[data-ui="modern"] .mu-en-seg { position: relative; display: grid; grid-template-columns: 1fr 1fr; padding: 4px; border-radius: 99px; background: rgba(0, 0, 0, .28); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-en-seg__thumb { position: absolute; top: 4px; bottom: 4px; left: 4px; width: calc(50% - 4px); border-radius: 99px; background: var(--lg-control-on); box-shadow: 0 4px 14px rgba(0, 0, 0, .3); transition: transform .45s var(--lg-spring); }
    html[data-ui="modern"] .mu-desk-enroll[data-method="agent"] .mu-en-seg__thumb { transform: translateX(100%); }
    html[data-ui="modern"] .mu-en-seg button { position: relative; z-index: 1; padding: 10px 12px; border: 0; border-radius: 99px; background: transparent; font: inherit; font-size: 14px; font-weight: 600; color: var(--lg-text-2); cursor: pointer; transition: color .25s; }
    html[data-ui="modern"] .mu-en-seg button[aria-selected="true"] { color: var(--lg-on-light); }
    html[data-ui="modern"] .mu-en-pane { display: grid; gap: 14px; animation: mu-en-fade .4s var(--lg-spring); }
    html[data-ui="modern"] .mu-en-pane[hidden] { display: none; }

    {{-- The hero: the one-click installer and its three steps as a vertical timeline --}}
    html[data-ui="modern"] .mu-en-hero { display: grid; gap: 16px; padding: 18px 20px; border-radius: var(--lg-r-lg); background: rgba(255, 255, 255, .06); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-en-hero__top { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 12px; }
    html[data-ui="modern"] .mu-en-hero h3 { margin: 4px 0 2px; font-size: 1.5rem; font-weight: 700; letter-spacing: -.025em; }
    html[data-ui="modern"] .mu-en-ping { position: relative; width: 8px; height: 8px; border-radius: 50%; background: var(--lg-ok); }
    html[data-ui="modern"] .mu-en-ping::after { content: ""; position: absolute; inset: 0; border-radius: 50%; border: 1px solid var(--lg-ok); animation: mu-en-ping 2.8s ease-out infinite; }
    @keyframes mu-en-ping { from { transform: scale(1); opacity: .8; } to { transform: scale(3.2); opacity: 0; } }
    html[data-ui="modern"] .mu-en-chips { display: flex; flex-wrap: wrap; align-content: flex-start; gap: 6px; }
    html[data-ui="modern"] .mu-en-chip { padding: 5px 12px; border-radius: 99px; font-size: 12.5px; color: var(--lg-text-2); background: var(--lg-control); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-en-chip strong { color: var(--lg-text); font-weight: 600; }
    html[data-ui="modern"] .mu-en-steps { list-style: none; display: grid; gap: 0; position: relative; }
    html[data-ui="modern"] .mu-en-steps li { position: relative; display: grid; grid-template-columns: 22px minmax(0, 1fr); gap: 14px; padding: 0 0 18px; opacity: .62; transition: opacity .4s; }
    html[data-ui="modern"] .mu-en-steps li:last-child { padding-bottom: 0; }
    html[data-ui="modern"] .mu-en-steps li:not(:last-child)::before { content: ""; position: absolute; left: 10px; top: 22px; bottom: 0; width: 2px; border-radius: 2px; background: var(--lg-sep); }
    html[data-ui="modern"] .mu-en-steps li:not(:last-child)::after { content: ""; position: absolute; left: 10px; top: 22px; bottom: 0; width: 2px; border-radius: 2px; background: #f5f5f7; transform: scaleY(0); transform-origin: top; transition: transform .7s var(--lg-spring); }
    html[data-ui="modern"] .mu-en-steps__dot { width: 22px; height: 22px; border-radius: 50%; border: 2px solid rgba(255, 255, 255, .4); background: rgba(0, 0, 0, .3); transition: background .3s, border-color .3s, box-shadow .3s; }
    html[data-ui="modern"] .mu-en-steps__k { font-size: 11px; font-weight: 600; letter-spacing: .1em; text-transform: uppercase; color: var(--lg-text-3); }
    html[data-ui="modern"] .mu-en-steps__t { font-size: 15.5px; font-weight: 650; color: var(--lg-text); }
    html[data-ui="modern"] .mu-en-steps__d { font-size: 13px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-en-steps[data-phase="0"] li:first-child, html[data-ui="modern"] .mu-en-steps li.is-on { opacity: 1; }
    html[data-ui="modern"] .mu-en-steps li.is-on .mu-en-steps__dot { background: #f5f5f7; border-color: #f5f5f7; box-shadow: 0 0 0 5px rgba(255, 255, 255, .16); }
    html[data-ui="modern"] .mu-en-steps li.is-done .mu-en-steps__dot { background: var(--lg-ok); border-color: var(--lg-ok); }
    html[data-ui="modern"] .mu-en-steps li.is-done { opacity: 1; }
    html[data-ui="modern"] .mu-en-steps li.is-done::after { transform: scaleY(1); }
    html[data-ui="modern"] .mu-en-steps li.is-on .mu-en-steps__dot { animation: mu-en-pulse 1.4s ease-in-out infinite; }
    @keyframes mu-en-pulse { 50% { box-shadow: 0 0 0 9px rgba(255, 255, 255, 0); } }

    {{-- Buttons: capsules --}}
    html[data-ui="modern"] .mu-en-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
    html[data-ui="modern"] .mu-en-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 44px; padding: 0 22px; border-radius: 99px; font: inherit; font-size: 14.5px; font-weight: 600; text-decoration: none; cursor: pointer; color: var(--lg-text); background: var(--lg-control); border: 1px solid var(--lg-border); box-shadow: inset 0 1px 0 rgba(255, 255, 255, .25); transition: transform .3s var(--lg-spring), background .2s, box-shadow .2s; }
    html[data-ui="modern"] .mu-en-btn:hover { transform: translateY(-2px); background: rgba(255, 255, 255, .22); }
    html[data-ui="modern"] .mu-en-btn:active { transform: scale(.97); }
    html[data-ui="modern"] .mu-en-btn--primary { color: var(--lg-on-light) !important; background: var(--lg-control-on); border-color: transparent; box-shadow: 0 10px 26px rgba(0, 0, 0, .3); }
    html[data-ui="modern"] .mu-en-btn--primary:hover { background: #fff; }
    html[data-ui="modern"] .mu-en-btn--block { width: 100%; }
    html[data-ui="modern"] .mu-en-btn:disabled { opacity: .6; cursor: progress; transform: none; }
    html[data-ui="modern"] .mu-en-btn.is-copied { animation: mu-en-copied .6s var(--lg-spring); }
    @keyframes mu-en-copied { 40% { transform: scale(1.07); } }
    html[data-ui="modern"] .mu-desk-enroll .mu-en-nolive { font-size: 13.5px; font-weight: 600; color: var(--lg-warn); }
    html[data-ui="modern"] .mu-desk-enroll .mu-en-status { padding: 10px 14px; border-radius: var(--lg-r-sm); font-size: 13.5px; background: rgba(255, 255, 255, .08); border: 1px solid var(--lg-sep); animation: mu-en-fade .3s; }
    html[data-ui="modern"] .mu-desk-enroll .mu-en-status[hidden] { display: none; }
    html[data-ui="modern"] .mu-desk-enroll .mu-en-status[data-kind="ok"] { border-color: color-mix(in srgb, var(--lg-ok) 60%, transparent); }
    html[data-ui="modern"] .mu-desk-enroll .mu-en-status[data-kind="bad"] { border-color: color-mix(in srgb, var(--lg-bad) 70%, transparent); color: var(--lg-bad); }

    {{-- Agent pane --}}
    html[data-ui="modern"] .mu-en-list { list-style: none; display: grid; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .06); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-en-list li { display: grid; grid-template-columns: 28px minmax(0, 1fr); gap: 12px; align-items: start; padding: 13px 16px; font-size: 14px; color: var(--lg-text); }
    html[data-ui="modern"] .mu-en-list li + li { margin-left: 16px; padding-left: 0; border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-en-list__n { display: grid; place-items: center; width: 26px; height: 26px; border-radius: 50%; font-size: 13px; font-weight: 700; background: var(--lg-control); }
    html[data-ui="modern"] .mu-desk-enroll .mu-en-note { padding: 14px 16px; border-radius: var(--lg-r-md); font-size: 13.5px; color: var(--lg-text-2); background: rgba(255, 255, 255, .06); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-desk-enroll .mu-en-note__t { font-weight: 650; color: var(--lg-text); margin-bottom: 2px; }

    {{-- Step 3: inset grouped form --}}
    html[data-ui="modern"] .mu-en-form { display: grid; gap: 14px; }
    html[data-ui="modern"] .mu-en-group { display: grid; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .07); border: 1px solid var(--lg-sep); overflow: hidden; }
    html[data-ui="modern"] .mu-en-row { display: grid; grid-template-columns: minmax(0, auto) minmax(0, 1fr); align-items: center; gap: 12px; padding: 12px 16px; font-size: 14px; color: var(--lg-text); }
    html[data-ui="modern"] .mu-en-row + .mu-en-row { margin-left: 16px; padding-left: 0; border-top: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-en-row:not(.mu-en-switch) > span:first-child { color: var(--lg-text-2); white-space: nowrap; }
    html[data-ui="modern"] .mu-en-row :is(input:not([type="checkbox"]), select) { width: 100%; min-width: 0; padding: 6px 0 !important; min-height: 0 !important; height: auto !important; border: 0 !important; border-radius: 0 !important; background: transparent !important; color: var(--lg-text); font: inherit; text-align: right; outline: none; box-shadow: none !important; }
    html[data-ui="modern"] .mu-en-row select option { color: #111; }
    html[data-ui="modern"] .mu-en-row--stack { grid-template-columns: minmax(0, 1fr); gap: 2px; }
    html[data-ui="modern"] .mu-en-row--stack input { text-align: left !important; font-size: 13px; }
    html[data-ui="modern"] .mu-en-row:focus-within { background: rgba(255, 255, 255, .06); }

    {{-- iOS switch --}}
    html[data-ui="modern"] .mu-en-switch { position: relative; }
    html[data-ui="modern"] .mu-en-switch:not(.mu-en-switch--row) { grid-template-columns: minmax(0, 1fr) auto; cursor: pointer; }
    html[data-ui="modern"] .mu-en-switch--row { display: flex; align-items: center; gap: 12px; font-size: 13.5px; color: var(--lg-text-2); cursor: pointer; }
    html[data-ui="modern"] .mu-en-switch__text { font-size: 12.5px; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-en-switch__text strong { color: var(--lg-text); }
    html[data-ui="modern"] .mu-en-switch input { position: absolute; opacity: 0; width: 1px; height: 1px; }
    html[data-ui="modern"] .mu-en-switch__ui { position: relative; flex: none; width: 51px; height: 31px; border-radius: 99px; background: rgba(255, 255, 255, .2); transition: background .3s; }
    html[data-ui="modern"] .mu-en-switch__ui::after { content: ""; position: absolute; top: 2px; left: 2px; width: 27px; height: 27px; border-radius: 50%; background: #fff; box-shadow: 0 2px 6px rgba(0, 0, 0, .35); transition: transform .35s var(--lg-spring); }
    html[data-ui="modern"] .mu-en-switch input:checked + .mu-en-switch__ui { background: var(--lg-control-on); }
    html[data-ui="modern"] .mu-en-switch input:checked + .mu-en-switch__ui::after { background: var(--lg-on-light, #0b0b0f); }
    html[data-ui="modern"] .mu-en-switch input:checked + .mu-en-switch__ui::after { transform: translateX(20px); }
    html[data-ui="modern"] .mu-en-switch input:focus-visible + .mu-en-switch__ui { outline: 2px solid #f5f5f7; outline-offset: 2px; }
    html[data-ui="modern"] .mu-en-switch--row .mu-en-switch__ui { order: -1; }
    html[data-ui="modern"] .mu-en-switch--row > span:last-child { flex: 1 1 0; min-width: 0; text-align: left; }

    {{-- The generated installer --}}
    html[data-ui="modern"] .mu-en-ready { animation-name: mu-en-rise; }
    html[data-ui="modern"] .mu-en-okmark { width: 14px; height: 14px; border-radius: 50%; background: var(--lg-ok); box-shadow: 0 0 0 5px rgba(52, 211, 153, .22); animation: mu-en-beat-ok 2.6s ease-in-out infinite; }
    @keyframes mu-en-beat-ok { 50% { box-shadow: 0 0 0 10px rgba(52, 211, 153, 0); } }
    html[data-ui="modern"] .mu-en-code { display: grid; gap: 10px; padding: 16px; border-radius: var(--lg-r-md); background: rgba(0, 0, 0, .26); border: 1px solid var(--lg-sep); }
    html[data-ui="modern"] .mu-en-code textarea { width: 100%; min-height: 96px; resize: vertical; padding: 12px 14px; border-radius: var(--lg-r-sm); border: 1px solid var(--lg-sep); background: rgba(0, 0, 0, .3); color: var(--lg-text); font-family: var(--mu-mono, ui-monospace, Menlo, Consolas, monospace); font-size: 12.5px; line-height: 1.5; }

    {{-- Tokens: inset list --}}
    html[data-ui="modern"] .mu-en-tokhead { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 6px 16px; }
    html[data-ui="modern"] .mu-en-tok { --c: #a1a1aa; display: grid; grid-template-columns: auto minmax(0, 1fr) auto; align-items: center; gap: 14px; padding: 12px 4px; border-top: 1px solid var(--lg-sep); animation: mu-en-fade .5s backwards; animation-delay: calc(.5s + var(--i, 0) * 70ms); }
    html[data-ui="modern"] .mu-en-tok[data-state="used"] { --c: var(--lg-ok); }
    html[data-ui="modern"] .mu-en-tok[data-state="expired"] { --c: var(--lg-bad); }
    html[data-ui="modern"] .mu-en-tok[data-state="active"] { --c: #f5f5f7; }
    html[data-ui="modern"] .mu-en-tok__mark { width: 10px; height: 10px; border-radius: 50%; background: var(--c); }
    html[data-ui="modern"] .mu-en-tok[data-state="active"] .mu-en-tok__mark { animation: mu-en-beat-w 3s ease-in-out infinite; }
    @keyframes mu-en-beat-w { 50% { box-shadow: 0 0 0 6px rgba(255, 255, 255, .0); } 0%, 100% { box-shadow: 0 0 0 3px rgba(255, 255, 255, .2); } }
    html[data-ui="modern"] .mu-en-tok__main { min-width: 0; display: grid; gap: 2px; }
    html[data-ui="modern"] .mu-en-tok__side { display: grid; justify-items: end; gap: 3px; min-width: 0; }
    html[data-ui="modern"] .mu-en-pill { padding: 3px 12px; border-radius: 99px; font-size: 12.5px; font-weight: 600; color: var(--c); background: color-mix(in srgb, var(--c) 14%, transparent); border: 1px solid color-mix(in srgb, var(--c) 40%, transparent); }
    html[data-ui="modern"] .mu-desk-enroll .mu-en-empty { padding: 14px 0; font-size: 14px; color: var(--lg-text-2); border-top: 1px solid var(--lg-sep); }

    @media (max-width: 1100px) {
        html[data-ui="modern"] .mu-en-grid { grid-template-columns: minmax(0, 1fr); }
        html[data-ui="modern"] .mu-en-side { position: static; }
    }
    @media (max-width: 640px) {
        html[data-ui="modern"] .mu-en-os { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        html[data-ui="modern"] .mu-en-panel { padding: 16px; }
        html[data-ui="modern"] .mu-en-seg button { font-size: 12.5px; padding: 10px 6px; }
        html[data-ui="modern"] .mu-en-tok { grid-template-columns: auto minmax(0, 1fr); }
        html[data-ui="modern"] .mu-en-tok__side { grid-column: 2; justify-items: start; }
        html[data-ui="modern"] .mu-en-row { grid-template-columns: minmax(0, 1fr); gap: 2px; }
        html[data-ui="modern"] .mu-en-row :is(input:not([type="checkbox"]), select) { text-align: left; }
        html[data-ui="modern"] .mu-en-actions .mu-en-btn { flex: 1 1 100%; }
    }
    @media (prefers-reduced-motion: reduce) {
        html[data-ui="modern"] .mu-desk-enroll, html[data-ui="modern"] .mu-desk-enroll *, html[data-ui="modern"] .mu-desk-enroll *::before, html[data-ui="modern"] .mu-desk-enroll *::after { animation: none !important; transition: none !important; }
    }
</style>

<script>
    (function () {
        var root = document.querySelector('[data-mu-desk="enroll"]');
        if (!root || document.documentElement.dataset.ui !== 'modern') { return; }
        var word = function (k) { var el = root.querySelector('[data-mu-en-words] [data-w="' + k + '"]'); return el ? el.textContent.trim() : k; };

        // Step 1: the device. Only Windows PCs can be enrolled, the rest show a note and dim the next steps.
        var hint = root.querySelector('[data-mu-en-oshint]');
        root.querySelectorAll('[data-mu-en-os]').forEach(function (b) {
            b.addEventListener('click', function () {
                var os = b.getAttribute('data-mu-en-os');
                root.querySelectorAll('[data-mu-en-os]').forEach(function (o) { o.setAttribute('aria-checked', o === b ? 'true' : 'false'); });
                root.setAttribute('data-os', os);
                root.setAttribute('data-os-ok', os === 'windows' ? '1' : '0');
                if (hint) { hint.hidden = os === 'windows'; }
            });
        });

        // Step 2: the way, a segmented control over two panes.
        function method(name) {
            root.setAttribute('data-method', name);
            root.querySelectorAll('[data-mu-en-method]').forEach(function (b) { b.setAttribute('aria-selected', b.getAttribute('data-mu-en-method') === name ? 'true' : 'false'); });
            root.querySelectorAll('[data-mu-en-pane]').forEach(function (p) { p.hidden = p.getAttribute('data-mu-en-pane') !== name; });
        }
        root.querySelectorAll('[data-mu-en-method]').forEach(function (b) { b.addEventListener('click', function () { method(b.getAttribute('data-mu-en-method')); }); });
        if (root.querySelector('[data-mu-en-ready]')) { method('agent'); }

        // The one-click installer: the three steps light up as the request runs.
        var btn = document.getElementById('mu-one-click-install'), status = document.getElementById('mu-one-click-status'), steps = root.querySelector('[data-mu-en-steps]');
        var label = root.querySelector('[data-mu-en-oneclick-label]');
        function phase(n, failed) {
            if (!steps) { return; }
            steps.setAttribute('data-phase', String(n));
            Array.prototype.forEach.call(steps.children, function (li, i) {
                li.classList.toggle('is-done', !failed && i < n - 1 || (!failed && n === 4));
                li.classList.toggle('is-on', !failed && i === n - 1 && n < 4);
            });
        }
        function say(kind, text) { status.hidden = false; status.setAttribute('data-kind', kind); status.textContent = text; }
        if (btn && status) {
            btn.addEventListener('click', async function () {
                btn.disabled = true;
                if (label) { label.textContent = word('preparing'); }
                say('', word('preparing_bundle'));
                phase(1);
                try {
                    var response = await fetch(@json($generateInstallJsonUrl), {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': @json(csrf_token()) },
                        body: JSON.stringify({
                            release_id: btn.getAttribute('data-release-id'),
                            expires_hours: 87600,
                            api_base_url: btn.getAttribute('data-api-base-url'),
                            public_base_url: btn.getAttribute('data-public-base-url'),
                            install_mode: 'silent',
                            lab_allow_http: !!(document.getElementById('mu-lab-allow-http-oneclick') || {}).checked
                        })
                    });
                    var data = await response.json().catch(function () { return {}; });
                    if (!response.ok) { phase(0, true); say('bad', data.message || word('failed')); return; }
                    var bundle = data.bundle || {};
                    phase(2);
                    say('ok', word('ready'));
                    if (bundle.certificate_warning && bundle.certificate_warning.host) {
                        phase(0, true);
                        say('bad', word('cert') + ' ' + bundle.certificate_warning.host + ': ' + word('cert_fix'));
                    } else {
                        setTimeout(function () { phase(3); }, 900);
                    }
                    if (bundle.launcher_url || bundle.script_url) { window.open(bundle.launcher_url || bundle.script_url, '_blank', 'noopener'); }
                } catch (err) {
                    phase(0, true);
                    say('bad', word('request_failed'));
                } finally {
                    btn.disabled = false;
                    if (label) { label.textContent = word('oneclick'); }
                }
            });
        }

        // Copy buttons
        root.querySelectorAll('[data-mu-copy]').forEach(function (b) {
            b.addEventListener('click', async function () {
                var target = document.getElementById(b.getAttribute('data-mu-copy'));
                if (!target) { return; }
                var text = b.querySelector('span'), original = text ? text.textContent : '';
                try {
                    await navigator.clipboard.writeText(target.value || target.textContent || '');
                    if (text) { text.textContent = word('copied'); }
                    b.classList.remove('is-copied'); void b.offsetWidth; b.classList.add('is-copied');
                    setTimeout(function () { if (text) { text.textContent = original; } b.classList.remove('is-copied'); }, 1500);
                } catch (e) { target.focus(); target.select(); }
            });
        });

        var ready = document.getElementById('mu-en-ready');
        if (ready && ready.scrollIntoView) { setTimeout(function () { ready.scrollIntoView({ block: 'start', behavior: 'smooth' }); }, 400); }
    })();
</script>
