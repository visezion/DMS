<x-admin-layout title="Docs" heading="Project Documentation">
    @php
        $featureGuides = [
            [
                'title' => 'Overview Dashboard',
                'summary' => 'Use the dashboard as the first stop for fleet health, rollout risk, and security posture.',
                'paths' => ['/admin'],
                'works' => [
                    'The dashboard aggregates device state, job outcomes, security posture, and operational controls into one admin landing page.',
                    'It is meant to answer what changed, what is broken, and where you should drill in next.',
                    'The value of the dashboard is navigation: it should send you to Devices, Jobs, Policies, or Security Hardening to take action.',
                ],
                'example_title' => 'Example: investigate a bad rollout',
                'example_steps' => [
                    'You notice failed jobs or a lower security score after a change window.',
                    'Open the affected metric from Overview, inspect the impacted devices, then move into Jobs or Policies to rerun, remove, or correct the rollout.',
                ],
            ],
            [
                'title' => 'Enroll Devices',
                'summary' => 'Bring a new Windows endpoint under management using the browser-based install script.',
                'paths' => ['/admin/enroll-devices', '/admin/devices'],
                'works' => [
                    'One-Click Install Agent generates a fresh enrollment token and opens a signed PowerShell install script.',
                    'Run the script as Administrator on the target PC so the agent enrolls, starts the Windows service, and begins heartbeat/check-in traffic.',
                    'After enrollment, the device appears in Devices and becomes available for group membership, policy assignment, package deployment, and jobs.',
                ],
                'example_title' => 'Example: onboard a new lab PC',
                'example_steps' => [
                    'Open Enroll Devices, click One-Click Install Agent, and run the script on LAB-PC-22 as Administrator.',
                    'Confirm the device appears in Devices, then add it to the Student Lab group so it inherits the correct restrictions and packages.',
                ],
            ],
            [
                'title' => 'Devices',
                'summary' => 'Manage one endpoint directly when you need diagnostics, lifecycle actions, or emergency targeting.',
                'paths' => ['/admin/devices', '/admin/devices/{deviceId}', '/admin/devices/{deviceId}/live'],
                'works' => [
                    'The Devices list is the operational inventory for hostnames, status, agent version, and last check-in.',
                    'Device Detail shows deeper data such as inventory, network information, assignments, and queued actions.',
                    'From a device you can re-enroll, reboot, uninstall the agent, remove assignments, or queue one-off actions when group targeting is too broad.',
                ],
                'example_title' => 'Example: fix one offline laptop',
                'example_steps' => [
                    'Search for a staff laptop in Devices and open Device Detail.',
                    'Use the live view to confirm recent check-in and inventory, then queue a reboot or remove a bad assignment if that single device is broken.',
                ],
            ],
            [
                'title' => 'Groups',
                'summary' => 'Groups are the main targeting container for members, policies, packages, and bundled lockdown workflows.',
                'paths' => ['/admin/groups', '/admin/groups/{groupId}'],
                'works' => [
                    'A group collects devices so you can assign policy versions and package deployments once instead of device by device.',
                    'Group Detail lets admins search and add members, then attach policies and packages from searchable pickers.',
                    'The kiosk lockdown bundle composes multiple existing policies into one controlled rollout for labs or kiosks.',
                ],
                'example_title' => 'Example: build a student lab group',
                'example_steps' => [
                    'Create a group named Student Lab - Floor 2, then search and add the classroom devices as members.',
                    'Apply the kiosk lockdown bundle and add required packages so every current and future member receives the same baseline.',
                ],
            ],
            [
                'title' => 'Software Packages',
                'summary' => 'Packages are the software catalog for install, uninstall, versioning, and rollout history.',
                'paths' => ['/admin/packages', '/admin/packages/{packageId}'],
                'works' => [
                    'Create a package shell first, then add versions with artifacts or source URIs, hashes, detection rules, and install arguments.',
                    'Each version can be deployed to a device, a group, or all devices through the package detail view.',
                    'Deployment results are recorded through jobs and deployment history so admins can see what shipped and what failed.',
                ],
                'example_title' => 'Example: deploy Notepad++',
                'example_steps' => [
                    'Create a Notepad++ package, add version 8.9.2 with detection data, then open that version in Package Detail.',
                    'Deploy the version to the Accounting group and monitor completion in Deployment History and Jobs.',
                ],
            ],
            [
                'title' => 'Policies',
                'summary' => 'Policies are versioned configuration rules that can be assigned safely and removed cleanly.',
                'paths' => ['/admin/policies', '/admin/policies/{policyId}', '/admin/catalog'],
                'works' => [
                    'A policy contains one or more typed rules such as registry, firewall, local_group, command, DNS, or network_adapter.',
                    'Admins assign a specific policy version to a device or group so changes are explicit and auditable.',
                    'When a policy is removed, the platform can queue cleanup logic so Windows returns to its default or previous state where supported.',
                ],
                'example_title' => 'Example: restrict a student lab safely',
                'example_steps' => [
                    'Assign Disable Control Panel and Student Lab - Local Admin Restriction to the Student Lab group.',
                    'If the group no longer needs those controls, remove the assignments and the cleanup logic restores the Control Panel default and previous local admin state.',
                ],
            ],
            [
                'title' => 'Network Policies',
                'summary' => 'Network policy rules let admins manage DNS and IPv4 adapter state without raw command payloads.',
                'paths' => ['/admin/policies/{policyId}'],
                'works' => [
                    'DNS rules support automatic or manual server configuration and can target adapters by alias, index, or description.',
                    'Network adapter rules support DHCP or static IPv4 settings, including subnet mask or gateway data through the guided editor.',
                    'Removal behavior is important: DNS returns to automatic and IPv4 returns to DHCP when the policy cleanup runs.',
                ],
                'example_title' => 'Example: set branch office DNS',
                'example_steps' => [
                    'Create a DNS policy that targets the Ethernet adapter and sets preferred and alternate DNS servers for the branch office.',
                    'Assign it to the branch group, then remove it later to send those devices back to automatic DNS.',
                ],
            ],
            [
                'title' => 'Jobs',
                'summary' => 'Jobs are the execution layer for packages, policies, reboots, commands, updates, and rollback operations.',
                'paths' => ['/admin/jobs', '/admin/jobs/{jobId}'],
                'works' => [
                    'Every remote operation eventually becomes a job and one or more device runs with statuses such as pending, running, acked, completed, or failed.',
                    'The Jobs page lets admins queue a new job manually, filter the current queue, rerun items, and inspect payload history.',
                    'Jobs are the main place to confirm whether a rollout actually executed on endpoints, not just whether it was assigned in the UI.',
                ],
                'example_title' => 'Example: test a command on one endpoint',
                'example_steps' => [
                    'Queue a run_command job with a simple payload such as hostname against a single device.',
                    'Watch the status move through pending to completed, then open the job detail to verify the output and timing.',
                ],
            ],
            [
                'title' => 'Agent Delivery',
                'summary' => 'This tool manages the full agent release lifecycle and update workflow.',
                'paths' => ['/admin/agent'],
                'works' => [
                    'Agent Delivery handles release upload or autobuild, release activation, installer generation, push updates, and connectivity checks.',
                    'Autobuild requires the .NET SDK 10.x (x64) on the host that runs the build script.',
                    'Use the connectivity test to confirm API endpoints are reachable from client PCs before deployment.',
                ],
                'example_title' => 'Example: ship a new agent release',
                'example_steps' => [
                    'Autobuild or upload agent release 1.3.0, activate it, and generate a fresh install script for new devices.',
                    'Run the script on a pilot device, verify clean check-ins, then push update so enrolled devices move to the new release.',
                ],
            ],
            [
                'title' => 'Settings and Security Hardening',
                'summary' => 'Settings control global safety rails, trust boundaries, branding, and authentication posture.',
                'paths' => ['/admin/settings', '/admin/security-hardening', '/admin/settings/branding'],
                'works' => [
                    'Operations controls include kill switch, retry counts, backoff, behavior detection mode, and script hash allowlist controls.',
                    'Security settings cover signature bypass rules, auth hardening, HTTPS app URL, and other trust-sensitive options.',
                    'These are high-impact controls because they affect the whole platform, not just one device or group.',
                ],
                'example_title' => 'Example: freeze dispatch during maintenance',
                'example_steps' => [
                    'Before backend maintenance, enable the kill switch in Settings so no new dispatches are sent.',
                    'Complete the maintenance, verify health, then disable the kill switch so normal delivery resumes.',
                ],
            ],
            [
                'title' => 'Access Control, Audit Logs, and Notes',
                'summary' => 'Use these modules to control who can act, trace what happened, and keep shared operator notes.',
                'paths' => ['/admin/access', '/admin/audit', '/admin/notes'],
                'works' => [
                    'Access Control creates staff users, roles, and permission sets so teams only see or change the modules they own.',
                    'Audit Logs record important admin and device-side actions for forensics, compliance, and rollback analysis.',
                    'Admin Notes provide a lightweight internal knowledge base for change windows, exceptions, and operator reminders.',
                ],
                'example_title' => 'Example: delegate helpdesk access safely',
                'example_steps' => [
                    'Create a Helpdesk role with read access to Devices and Jobs but without policy or package write permissions.',
                    'When a change is made, use Audit Logs to see who performed it and pin a note with the agreed support procedure.',
                ],
            ],
            [
                'title' => 'API and Agent Flow',
                'summary' => 'The API and Windows agent form the execution pipeline behind every UI action.',
                'paths' => ['/api/v1/device/*', '/api/v1/admin/*'],
                'works' => [
                    'A device enrolls once, then repeatedly heartbeats, checks in for work, acknowledges job receipt, executes locally, and reports results back.',
                    'Admin APIs expose the same core entities that the web UI uses: devices, groups, packages, policies, jobs, and audit logs.',
                    'Understanding this flow matters when debugging because a UI issue may actually be a check-in, signing, or job-result problem.',
                ],
                'example_title' => 'Example: package deployment end-to-end',
                'example_steps' => [
                    'An admin deploys a package version to a group from the web UI.',
                    'The backend creates jobs, each device receives the command at check-in, downloads metadata, executes the install, and posts ACK plus result back to the API.',
                ],
            ],
        ];

        $capabilities = [
            [
                'title' => 'Enroll Windows Endpoints',
                'meaning' => 'Generate a signed PowerShell install script that enrolls a PC and starts the agent service.',
                'example' => 'Onboard LAB-PC-22, then verify it appears in Devices within minutes.',
            ],
            [
                'title' => 'Maintain Device Inventory',
                'meaning' => 'Track hostnames, OS details, agent version, IPs, and last check-in status.',
                'example' => 'Find a staff laptop, confirm it is online, and review hardware inventory.',
            ],
            [
                'title' => 'Target with Groups',
                'meaning' => 'Use groups as the targeting layer for policies, packages, and jobs.',
                'example' => 'Add classroom devices to Student Lab - Floor 2 and manage them as one unit.',
            ],
            [
                'title' => 'Deploy Software Packages',
                'meaning' => 'Create package versions with hashes and detection rules, then deploy to devices or groups.',
                'example' => 'Deploy Notepad++ to Accounting and monitor job completion.',
            ],
            [
                'title' => 'Apply Policy Rules',
                'meaning' => 'Assign versioned policy rules (registry, firewall, DNS, scheduled tasks, etc.) with cleanup logic.',
                'example' => 'Disable Control Panel for student labs, then remove it to restore defaults.',
            ],
            [
                'title' => 'Run Jobs and Actions',
                'meaning' => 'Queue install/uninstall, run_command, snapshots, reboot, and update actions across targets.',
                'example' => 'Run hostname on one endpoint to validate connectivity.',
            ],
            [
                'title' => 'Agent Release Lifecycle',
                'meaning' => 'Upload or autobuild releases, activate them, and push updates to the fleet.',
                'example' => 'Activate agent 1.3.0, pilot on one device, then push update to all devices.',
            ],
            [
                'title' => 'Security and Operations Controls',
                'meaning' => 'Kill switch, signature allowlist controls, auth posture, and environment hardening.',
                'example' => 'Enable kill switch during maintenance to pause dispatch.',
            ],
            [
                'title' => 'Audit and Access Control',
                'meaning' => 'Role-based access and an immutable audit trail for changes and actions.',
                'example' => 'Grant helpdesk read-only access and audit who changed a policy.',
            ],
            [
                'title' => 'Endpoint Intelligence (Optional)',
                'meaning' => 'Collect health and behavior telemetry and surface incidents, risk, and remediation queues.',
                'example' => 'Review a new incident and approve remediation.',
            ],
        ];

        $intelligenceModules = [
            [
                'title' => 'Health',
                'path' => '/admin/intelligence/health',
                'meaning' => 'Shows fleet health, unhealthy devices, stale telemetry, and the best place to start triage.',
            ],
            [
                'title' => 'Risk',
                'path' => '/admin/intelligence/risk',
                'meaning' => 'Highlights elevated risk, active findings, and which devices or signals require deeper investigation.',
            ],
            [
                'title' => 'Incidents',
                'path' => '/admin/intelligence/incidents',
                'meaning' => 'Groups related findings into an investigation view so operators can follow a security event instead of isolated alerts.',
            ],
            [
                'title' => 'Approvals',
                'path' => '/admin/intelligence/approvals',
                'meaning' => 'Queues remediation actions that need human approval before execution.',
            ],
            [
                'title' => 'Remediation',
                'path' => '/admin/intelligence/remediation',
                'meaning' => 'Tracks recommended, approved, executing, failed, and rolled-back remediation work.',
            ],
            [
                'title' => 'Autonomy',
                'path' => '/admin/intelligence/autonomy',
                'meaning' => 'Controls how much the platform can recommend, queue, or automatically carry out response actions.',
            ],
            [
                'title' => 'AI Assistant',
                'path' => '/admin/intelligence/assistant',
                'meaning' => 'Lets admins ask for explanation, triage help, and grounded next steps using current platform context.',
            ],
        ];

        $intelligenceWorkflow = [
            'Open Health first to see which devices are healthy, degraded, or critical and whether the telemetry is fresh enough to trust.',
            'Open Risk or Incidents when a device, finding, or pattern looks suspicious and you need to understand severity and scope.',
            'Review the proposed response in Approvals or Remediation before acting, especially when an action affects production users or critical devices.',
            'Use Autonomy settings to decide whether the platform should only recommend, require approval, or auto-execute under strict policy guardrails.',
            'Use the AI Assistant when you need a faster explanation of what the signals mean or which operational step to take next.',
        ];

        $protectionPages = [
            ['title' => 'Overview', 'path' => '/admin/protection', 'permission' => 'protection.view', 'meaning' => 'Counts of devices per protection status, installed engine versions, upcoming maintenance windows, the latest commands and events. Every enrolled device is counted in exactly one status.'],
            ['title' => 'Protected Devices', 'path' => '/admin/protection/devices', 'permission' => 'protection.view (actions need the permission of the action)', 'meaning' => 'Filter and sort devices, select some (or everything matching a filter) and act: freeze or thaw, thaw for N restarts, maintenance, status refresh, diagnostics, restart, shutdown, log off, lock, notify, Wake-on-LAN, deploy or uninstall the engine, push the console password. Device Detail shows the full report, history and command log.'],
            ['title' => 'Groups', 'path' => '/admin/protection/groups', 'permission' => 'protection.view (actions need the permission of the action)', 'meaning' => 'Protection status per device group, and the same actions for every member of a group.'],
            ['title' => 'Policies', 'path' => '/admin/protection/policies', 'permission' => 'protection.view; pushing and validating need protection.manage', 'meaning' => 'Lists the policies whose versions carry a workstation_protection rule. Create, version and assign them on the existing Policies pages; push a version straight to devices from here, or check a configuration without saving it.'],
            ['title' => 'Volume Management', 'path' => '/admin/protection/volumes', 'permission' => 'protection.view; changes need protection.manage', 'meaning' => 'Restore-on-restart per volume as last reported (now and at the next restart), with free space and overlay state. Turn it on or off for selected devices and adjust the overlay. Pick the provider (Auto, UWF or Native driver); the native driver takes secondary volumes and, when the device reports the system_volume capability, C:, with a RAM or disk overlay; the review step counts the targeted devices without that capability or not ready.'],
            ['title' => 'Persistent Storage', 'path' => '/admin/protection/persistent-storage', 'permission' => 'protection.view; requests need protection.manage', 'meaning' => 'Persistent spaces devices report (label, drive letter, host volume, size, status). The native driver supports them (up to 8 per volume, 64 MiB to 1 TiB) but creating or deleting one needs the host volume thawed; UWF refuses non-empty lists.'],
            ['title' => 'Maintenance Schedules', 'path' => '/admin/protection/schedules', 'permission' => 'protection.view; changes need protection.manage', 'meaning' => 'Recurring maintenance windows (once, daily, weekly, monthly in a time zone), their run history, blackout periods such as exam weeks, and maintenance started by hand.'],
            ['title' => 'Protection Events', 'path' => '/admin/protection/events', 'permission' => 'protection.view', 'meaning' => 'Events from device engines and from the server (status changes, restarts needed, overlay warnings), with filters and a daily trend.'],
            ['title' => 'Recovery Management', 'path' => '/admin/protection/recovery', 'permission' => 'protection.view for coverage and approvals; codes, their audit and engine uninstall need protection.recovery', 'meaning' => 'Recovery code responses for people standing at a locked device (shown once), the inbox of approvals for engine uninstalls and emergency recovery, and the audit of issued codes.'],
            ['title' => 'Engine & Driver Releases', 'path' => '/admin/protection/releases', 'permission' => 'protection.view; registering, activating, retiring, deleting and deploying need protection.releases', 'meaning' => 'Engine packages devices install from. A package can bundle the test-signed native kernel driver (driver/driver.json): its version, protocol and signing are shown per release, marked lab only.'],
            ['title' => 'Reports & Analytics', 'path' => '/admin/protection/reports', 'permission' => 'protection.view', 'meaning' => 'Maintenance and command outcomes in a date range, fullest overlays, and the devices that need attention now.'],
            ['title' => 'Protection Settings', 'path' => '/admin/protection/settings', 'permission' => 'protection.view; changes need protection.manage', 'meaning' => 'Offline threshold, command expiry, maintenance concurrency, approval rules, retention, the artifact base URL, and the local console password.'],
        ];

        $protectionPermissions = [
            ['slug' => 'protection.view', 'grants' => 'Every Workstation Protection page, read-only.'],
            ['slug' => 'protection.operate', 'grants' => 'Freeze, thaw, restart, shutdown, log off, lock, notify, status, diagnostics, cancel maintenance, Wake-on-LAN.'],
            ['slug' => 'protection.manage', 'grants' => 'Protection policy pushes, volumes and overlay, schedules, blackout periods, maintenance, settings and the console password.'],
            ['slug' => 'protection.recovery', 'grants' => 'Recovery code responses, emergency recovery, engine uninstall, and deciding those approvals.'],
            ['slug' => 'protection.releases', 'grants' => 'Engine releases and deploying the engine.'],
        ];

        $protectionSafety = [
            'Everything written to a protected volume is discarded at the next restart. Software, scripts and updates that must last belong in a maintenance window; Job Detail warns when a result says a change will be discarded.',
            'Freeze now, thaw, maintenance, restart, shutdown, log off, engine uninstall and recovery all pass a review step that shows the exact number of devices. Maintenance and engine uninstall also need a reason.',
            'Engine uninstall and emergency recovery codes need an approval from someone with protection.recovery. Until it is granted, no job exists and no code is released. Tick the Protection Settings option "The person who asks for an uninstall or an emergency recovery code cannot approve their own request" to forbid self-approval.',
            'A device is shown as Protected only when its engine read back and confirmed protection in the current session. A device that has not checked in recently is Offline whatever it last reported, and a device that never reported is Unknown. The legacy UWF policy compliance is never used for this.',
            'A recovery response is shown once, on the page that answers your request. It is not stored, not logged and not in any URL: do not refresh that page.',
            'The console password is stored only as a salted PBKDF2 hash. Pushing it sends the hash; devices keep the hash they already received until a new one arrives.',
            'The current engine build refuses thawed_locked, audit_only, locking users out during maintenance, and non-empty persistent spaces. The pages show these disabled or say so; no request for them succeeds.',
        ];

        $intelligenceImportance = [
            'It reduces alert noise by turning raw telemetry into prioritized health, risk, and incident views.',
            'It shortens response time because operators can move from detection to action without leaving the DMS control plane.',
            'It improves safety by routing actions through approvals, policy controls, audit logging, and rollback-aware remediation paths.',
            'It helps less experienced admins work consistently because the platform explains what is wrong and which next action is appropriate.',
        ];
    @endphp
<x-ui.page-header title="Docs" description="Operator handbook" help="The operator handbook for daily administration, incident response and rollout tasks." icon="book-open" />

    <section class="rounded-2xl border border-slate-200 bg-white p-5 doc-shell">
        <div class="space-y-4">
            <p class="text-sm text-slate-600">Operations, Security, Deployment, and API Guide. Jump to a section:</p>
            <div class="grid gap-2 text-xs sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
                <a href="#quick-start" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-center hover:bg-slate-50">Quick Start</a>
                <a href="#project-capabilities" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-center hover:bg-slate-50">Capabilities</a>
                <a href="#endpoint-intelligence" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-center hover:bg-slate-50">Intelligence Guide</a>
                <a href="#workstation-protection" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-center hover:bg-slate-50">Workstation Protection</a>
                <a href="#ui-updates" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-center hover:bg-slate-50">UI Updates</a>
                <a href="#feature-playbooks" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-center hover:bg-slate-50">Feature Guide</a>
                <a href="#admin-functions" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-center hover:bg-slate-50">Admin Functions</a>
                <a href="#agent-lifecycle" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-center hover:bg-slate-50">Agent Lifecycle</a>
                <a href="#api-reference" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-center hover:bg-slate-50">API Reference</a>
                <a href="#security-ops" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-center hover:bg-slate-50">Security & Ops</a>
                <a href="#troubleshooting" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-center hover:bg-slate-50">Troubleshooting</a>
                <a href="#runbooks" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-center hover:bg-slate-50">Runbooks</a>
                <a href="#sources" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-center hover:bg-slate-50">Source Files</a>
            </div>
        </div>
    </section>

    <section id="ui-updates" class="rounded-2xl bg-white border border-slate-200 p-5 space-y-4 doc-shell">
        <div class="flex items-center justify-between gap-3">
            <h3 class="font-semibold text-lg text-slate-900">UI Update Log</h3>
            <span class="doc-kbd">Last update: 2026-12-01</span>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-branding-everywhere">
            <p class="font-medium text-slate-900">Branding now applies to every page: one name, logo, favicon and colour everywhere.</p>
            <p>- Settings, Branding is now the single source for the console, sign-in, MFA, sign-up, the welcome page, the first-run setup wizard, the public help request form, all error pages (403, 404, 409, 419, 429, 500, 503), notification e-mails and printed asset labels. Page titles read "Page - Your name". Until a project name is set in Branding, your organisation name is used, then "DMS". Nothing is loaded from outside: the default mark and favicon are built in.</p>
            <p>- If a chosen colour is hard to read (for example light yellow), text and buttons automatically use a darker or lighter variant of it, in light and dark theme, so contrast stays at least 4.5:1. The colour you picked is still used for borders and tints. E-mails now have a branded header and a plain-text version. The agent's on-PC messages do not show the brand name yet. See docs/strategy/DESIGN_SYSTEM.md, Branding.</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-controller-split">
            <p class="font-medium text-slate-900">Behind the scenes: the admin console code is split by area. Nothing changes for you.</p>
            <p>- The single very large admin controller was split into focused controllers (devices, groups, packages, policies, jobs, agent delivery, access, settings, security, profile, tenants, docs, notes) with the shared logic moved into services. Every page, address, permission check, message and redirect behaves exactly as before. A new test checks that every route points at a real controller action, and module boundary rules (Deptrac) now run in CI so new cross-area dependencies are caught. See docs/strategy/MODULES.md.</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-backup-dr">
            <p class="font-medium text-slate-900">Backups and recovery: encrypted server backups, restore drills, configuration history, optional endpoint file backup.</p>
            <p>- New Settings, Backups and recovery page (permissions backup.view and backup.manage). DMS backs up its own database, signing keys, certificate authority, APP_KEY and settings on a schedule, encrypted to a public key. The matching secret key or passphrase is never stored on the server: keep it elsewhere, because without it a backup cannot be read. Each backup has a SHA-256 for every file, a daily integrity check, and a restore drill that loads the database into a temporary copy and checks it (the live database is never touched). Backups can be copied to a folder or share, an SFTP server or an S3-compatible store through Integrations. Download of an archive needs platform admin and your password and is audited. There is no restore button: restoring is done on the server with dmsctl restore. Events backup.failed and backup.verify_failed can be routed like any other.</p>
            <p>- New Settings, Configuration history page (config.history.view, config.history.rollback): every change to policies, protection policies, application control, agent policies and integration settings is kept as a version without secrets. See the difference between two versions, and roll back by creating a new version (a policy gets a new draft; enforcing application control and widened agent policies still need a second person).</p>
            <p>- Optional endpoint file backup (Backups, Endpoint file backup, permission endpoint_backup.manage): restic backs up user folders of Windows PCs to your own repository. DMS does not install restic: you give its path and SHA-256 and the agent refuses any other file. Credentials are delivered sealed to each PC. On DMS Freeze PCs keep data in persistent folders or on a data drive. The runbook for a lost server, a failed upgrade and branch relay continuity is docs/strategy/BACKUP_AND_DR.md.</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-branch-relays">
            <p class="font-medium text-slate-900">Branch relays: registry, enrolment, status, and delayed deliveries.</p>
            <p>- New Devices, Branch relays page (permissions relays.view and relays.manage). Register a relay (its id, name, site, the address devices use), get a one-time enrolment token (shown once, stored hashed, expires in 24 hours, replaced when you create a new one), and watch each relay: last heartbeat, version, uptime, queue waiting, items the server refused, download cache size and whether the server link is up. You can disable (temporary) or revoke (permanent) a relay; everything is in the audit log. The relay enrols itself with the token (POST /api/v1/relay/enroll) and then sends signed heartbeats.</p>
            <p>- Results, acknowledgements and reports that a relay held during a long outage are now accepted when it delivers them, up to 7 days after the device signed them (DMS_RELAY_MAX_AGE_SECONDS). The device's own signature is checked exactly as before and the relay only vouches for when it received the request. A delayed check-in or heartbeat gets no commands and does not mark the PC online now; the console shows when the relay delivered it. Each request can be used once, even after a server restart (nonces are kept in the database). A result or acknowledgement that arrives twice is applied once.</p>
            <p>- With mutual TLS set to required, a request through a registered relay is accepted on the relay's own client certificate (enter its serial or fingerprint on the relay). The address a relay forwards is trusted only from a registered relay. Check-in answers now include a list of the relays of the PC's organisation (the current agent ignores it). See docs/strategy/AGENT_GATEWAY.md section 7.</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-design-system">
            <p class="font-medium text-slate-900">Dashboard redesign: one navigation, icons, shared page header and components.</p>
            <p>- The sidebar is now grouped by use (Devices, Workstation Protection, Software and updates, Security, Endpoint intelligence, People and support, Classrooms and network, Records and help, Settings) and each group collapses. The desktop sidebar and the phone menu are the same list, and every link is still permission-filtered exactly as before. Agent delivery moved to Software and updates, Security hardening to Security, and Users and Roles to Settings. Experimental items are labelled.</p>
            <p>- Icons (Lucide, ISC licence) and a system font are bundled with the app: nothing is loaded from Google Fonts or any icon CDN any more. Package icons that are not stored locally show a neutral icon instead of calling an outside service.</p>
            <p>- The Overview page now shows only real numbers: key counts, a Needs attention list, quick actions for your role, job activity and recent devices and jobs. The old combined risk score and the empty behaviour feed were removed. Every top-level page starts with the same header (title, one sentence, main action). See docs/strategy/DESIGN_SYSTEM.md.</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-automation">
            <p class="font-medium text-slate-900">Automation: workflows with approvals, and an optional local AI model.</p>
            <p>- New Automation area (it replaces the "Endpoint intelligence" group; those pages are all still there under it, and the older remediation and autonomy pages are labelled Legacy with their data and links unchanged). A workflow is a trigger (schedule, a DMS event such as a protection alert, or by hand), optional conditions and steps. Three templates ship: Protected maintenance (approval, then the Updates module thaws, installs, verifies and re-freezes; a failed check discards the changes), Self-heal an unhealthy protected PC (diagnostics, ticket, approval, restart into the clean baseline, verify, resolve or escalate) and Device offline for N hours (notify and one summary ticket).</p>
            <p>- Safety: steps can only use a fixed list of actions that call the existing protection, patch, ticket and notification services. Anything that changes protection, power, software or updates needs an approval step before it, decided by a different person than the one who started the run; only a platform administrator can mark a workflow pre-approved (audited, cleared by any edit). Every workflow can be tried with a dry run that changes and sends nothing. Limits per workflow: devices per run, stop when too many devices fail, runs per hour, step and run time-outs, retries with back-off. Every step is audited and visible on the run page. Permissions: automation.view, automation.edit, automation.run, automation.publish, ai.use.</p>
            <p>- AI is optional and proposes only. Add an "AI model" under Settings, Integrations (Ollama, llama.cpp, vLLM or any OpenAI-compatible server; OpenAI is just one setting). The page shows green, amber or red licence guidance for the model name. Without one DMS says "Rule-based mode" and everything still works. The AI helpers summarise a device, explain a failed patch or workflow run, draft an internal ticket reply and draft a workflow; secrets are removed from prompts, prompts are size-limited and per organisation, every call is audited, and AI can never run, approve or publish. See docs/strategy/AUTOMATION_AND_AI.md.</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-network">
            <p class="font-medium text-slate-900">Network: what is on your network, switches and ports, and discarding maintenance changes.</p>
            <p>- New Network link: subnets (found automatically from the agents, or added by you) with how many addresses were seen and how full they are, devices that were seen but do not run the agent ("unknown devices": Enroll, Ignore, Create asset), address conflicts, a search by IP, MAC, name or vendor, and switches with their ports and the devices plugged into each port. Computers report their own interfaces and neighbour table; nothing is scanned unless an administrator opts a subnet in to a slow ping sweep (never larger than a /24, only private ranges).</p>
            <p>- Switches are read over SNMP (v2c, or v3 with authentication and encryption) by a computer that can reach them, so other sites work too. Credentials are stored encrypted and removed from the stored job when the result is in. Vendor names need the free IEEE list, imported under Network settings (it is not bundled). Optional integrations: NetBox (two-way subnets and addresses), LibreNMS and Zabbix (read only). Wake-on-LAN now uses real subnet sizes when known. Permissions: network.view, network.manage, network.probe. AI cannot scan, sweep, poll or wake. See docs/strategy/NETWORK.md.</p>
            <p>- New action "Discard maintenance changes" (device page in maintenance or unprotected state, and on a patch run that needs attention): throws away everything changed while the PC was thawed and returns it to its protected state. Always needs a reason and an approval; only DMS Native Protection (reboot to restore) devices support it. Engine 0.6.2-preview.</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-setup-pki">
            <p class="font-medium text-slate-900">First-run setup wizard, internal certificate authority and dmsctl.</p>
            <p>- New installs are set up in the browser at /setup: organization and time zone, first administrator (strong password and mandatory authenticator-app MFA), server address(es), and certificates. The wizard exists only until it is finished and only with the one-time token printed by <code>php artisan dms:setup --web</code> (Docker: <code>dmsctl setup-token</code>). Existing installations never get a wizard.</p>
            <p>- DMS can generate its own certificate authority (ECDSA P-256 root and issuing CA, keys encrypted with APP_KEY), issue the server certificate for your host names/IPs, renew it automatically 30 days before expiry, and pin the root in agent installers. Or import your own CA, or use a public/ACME certificate from your proxy. Nothing is purchased or sent to a third party.</p>
            <p>- Settings, Certificates & trust shows status and expiry warnings, lets a platform administrator download the root, re-issue the server certificate or rotate the issuing CA (password re-entry, audited), and has the switch for mutual TLS with device certificates (off by default; the agent does not request a client certificate yet). Browsers on PCs without the root installed will warn: the page explains how to install it without Group Policy.</p>
            <p>- <code>deploy/scripts/dmsctl</code>: install, status, backup (encrypted with age or openssl), restore with --verify, upgrade with automatic rollback. See docs/strategy/SETUP_AND_PKI.md.</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-remote-support">
            <p class="font-medium text-slate-900">Remote support (MeshCentral, Guacamole, RustDesk bring-your-own).</p>
            <p>- New Remote support page and a "Remote support" card on each computer's page: pick how (remote desktop, terminal or files through MeshCentral; RDP, SSH or VNC in the browser through Guacamole; or RustDesk on your own server), write a reason, and open a time-limited session. DMS does not include MeshCentral, Guacamole or RustDesk: you install them yourself, then add them under Settings, Integrations.</p>
            <p>- Rules per group decide whether the person at the PC is asked (a Yes/No box shown by the DMS agent, no answer counts as no), only told, or not asked at all (lab PCs; needs the new remote.unattended permission). A second person can be required to approve. Links are created when you click, expire, and are never stored. Every request, answer, approval, start and end is in the audit log, and "remote.session_started" can be routed to email, webhook or syslog.</p>
            <p>- AI, automation and API tokens can never start, approve or open a remote session. New permissions: remote.view, remote.start, remote.unattended. See docs/strategy/REMOTE_SUPPORT.md.</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-integrations">
            <p class="font-medium text-slate-900">Settings &gt; Integrations and Settings &gt; Organization.</p>
            <p>- New Integrations page: add email (SMTP), signed HTTPS webhook or syslog (SIEM) connectors from forms generated from each connector's schema. Secrets are stored encrypted and are never shown again. Test, enable/disable, health badge with last error, delivery log with retry, and Notification routing (which events go where).</p>
            <p>- Alerts are queued in an outbox and delivered in the background with retry and back-off, so an offline mail server or SIEM never slows or breaks DMS. Routable events: protection alerts, agent security events (for example missed check-ins) and approval requests. Needs the settings.manage permission.</p>
            <p>- New Organization page (name, support contact, time zone, default language, network form presets). The built-in example 10.0.0.x addresses in the DNS/IP policy forms are gone; set your own presets here.</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-identity">
            <p class="font-medium text-slate-900">Directory, single sign-on, security keys, local admin passwords and temporary admin rights.</p>
            <p>- New "Directory" page: people, groups (nested; static or filled by a rule such as department equals Science), units and computers linked to enrolled devices, with search, CSV import (preview first) and export. People can be suspended, disabled or marked deleted, and the dates are recorded. Connecting a directory server is optional.</p>
            <p>- Settings &gt; Integrations has two new connectors. "Directory server (LDAP / Active Directory)" reads people, groups, membership and computers on a schedule (encrypted connection required; a lab override exists), shows a preview of what a sync would change, and disables people who have been missing for a number of syncs. What comes from the directory is read-only in DMS. "Single sign-on (OpenID Connect)" lets administrators sign in with Keycloak, Entra ID, Okta or similar; only people whose groups map to a DMS role get in, and local sign-in with MFA stays available as break-glass.</p>
            <p>- My security keys (Directory &gt; My sign-in security): add several hardware keys or passkeys as the console second step; recovery codes still work (the recovery-code box on the sign-in page now accepts letters, as the codes contain them).</p>
            <p>- Local admin passwords: DMS sets a different random password for a local administrator account on each computer, keeps it encrypted, shows it only after you re-enter your password (audited, optionally approved by a second person) and changes it again after use. Temporary admin rights: request, second-person approval, the computer removes the rights on time by itself (also after a restart), revoke early at any time. See docs/strategy/IDENTITY.md.</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-lockdown">
            <p class="font-medium text-slate-900">Application control (lockdown): audit first, approve apps, then enforce.</p>
            <p>- New "Application control" page: each PC's mode (not set up, learning, enforcing) with audit progress in hours, the programs the PCs would have blocked with an "Allow this app" button (by fingerprint or whole folder), a "Ready to enforce" list and approvals waiting for a second person. Policies and a Lockdown card on the device page are included.</p>
            <p>- Enforce is refused by the server unless every PC audited long enough, DMS itself would not be blocked, and a second person approved it. "Revert to audit" is one click with no approval. USB rules: Block USB storage and Read-only USB storage presets.</p>
            <p>- AI assistants and automation cannot enforce, approve, remove or (by default) use the kill switch. Unsigned policies can be removed by a local administrator; DMS re-applies them. Students should not be local administrators.</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-patch">
            <p class="font-medium text-slate-900">Updates: Windows patch management that works with DMS Freeze.</p>
            <p>- New "Updates" section: counts of missing critical, important and other updates, the PCs missing critical updates, an update list with Approve and Decline (for every ring or one ring), rings (pilot, broad, late) with Windows Update for Business settings, and patch runs with live progress per PC.</p>
            <p>- PCs are scanned about once a day with the Windows Update Agent (read only, safe on protected PCs). A PC that was never scanned is shown as not scanned, never as up to date.</p>
            <p>- Protected PCs are never patched while frozen (the update would be discarded). A patch run thaws them (restart), installs the approved updates, restarts if Windows needs it (bounded), checks again, and freezes them again only when the check passes. If the check fails the PC stays unfrozen, a patch.failed alert is raised, and you choose: check again, or freeze it as it is. A run that restarts protected PCs needs a second person's approval.</p>
            <p>- AI assistants and automation may recommend updates; they cannot approve them or run a patch window. See docs/strategy/PATCH_MANAGEMENT.md.</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-assets-helpdesk">
            <p class="font-medium text-slate-900">Asset register, software licences, replacement planning and a helpdesk.</p>
            <p>- Assets &gt; Asset Register: one record per computer and per piece of equipment (monitors, printers, projectors). Enrolled computers appear by themselves from the agent inventory (manufacturer, model, serial, CPU, RAM, disk, OS, BIOS, MAC addresses) and stay up to date; other equipment is added by hand or by CSV (preview first). Each asset has a tag, status, condition, assigned person, site/building/room, purchase and warranty details, and an append-only history (assigned, moved, repaired, maintained, retired). Print barcode labels (Code 39) and export to CSV. Warranty dates are entered by you; DMS does not scrape manufacturer websites.</p>
            <p>- Software licences: installed software counted from inventory, licence records with seats, expiry and an encrypted key, and a compliance view (installs against seats). Replacement planning lists computers by age, warranty and RAM/disk thresholds that you set; no thresholds are built in. Reports show counts by status, age and warranty.</p>
            <p>- New Helpdesk link: tickets (incident, request, change, maintenance) with priority, SLA targets you configure, technician or team, comments (public or internal), attachments, history, and links to devices, assets and knowledge base articles. The ticket shows the device health and links to the existing device, protection, updates and diagnostics pages. Critical protection, security and patch events open an incident by themselves (one open ticket per device and event, repeats are counted). Changes need an approval from someone other than the requester. A secret-link request form lets people without a DMS account send requests (rate limited, honeypot, never confirms whether an address or ticket exists). An AI assistant may draft replies but a person must publish them; it cannot close or approve. Permissions: assets.view/manage, helpdesk.view/work/manage, kb.manage. See docs/strategy/ASSETS_AND_HELPDESK.md.</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-classroom">
            <p class="font-medium text-slate-900">Classrooms: rooms, timetable, lab profiles, exam mode and a teacher console.</p>
            <p>- New "Classrooms" section: rooms with their PCs (fill a room from a device group), a timetable of classes with a lecturer (a directory person) and a student group, and lab profiles (website allow or deny list, programs to close, USB block, exam mode, what happens when the class ends). When a class starts the profile is applied to the room's PCs; when it ends it is taken off, screens are unlocked and users are signed out or the PCs restart (a protected PC returns to its clean state). The PC also takes the profile off by itself at the end time if the server cannot be reached.</p>
            <p>- Teacher console (works on a tablet): live view of the room (online, who is signed in, locked), lock screens with a message, unlock, send a message, sign users out, restart, shut down, end class. A lecturer controls a room only while one of their own classes is running in it; Classrooms &gt; Usage shows busy hours and sign-ins per class (records are deleted after 180 days). Students see nothing.</p>
            <p>- Honest limits: website limits cover Edge and Chrome (plus a hosts-file block); program limits are a deterrent; a local administrator can bypass all of it, so students must use standard accounts. The lock screen needs the Dms.Agent.SessionHelper program next to the agent (otherwise the PC is sent to the sign-in screen). No screen thumbnails or keystroke capture exist. AI assistants may suggest, never lock, sign out or start exam mode. See docs/strategy/CLASSROOM.md.</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-feature-reality">
            <p class="font-medium text-slate-900">Feature reality cleanup: removed or relabelled anything that did not work.</p>
            <p>- Removed the Engine Tuning page (its proposals were hardcoded); the old link redirects to Autonomy. Removed the unused "mesh id" field from device Quick Edit.</p>
            <p>- Legacy UWF policy rules now report their true result. A UWF rule on a Windows edition without UWF stays non-compliant with the reason "not supported on this Windows edition" instead of being shown as compliant.</p>
            <p>- Assistant and autonomous response show "Rule-based mode (no AI model configured)" unless an OpenAI key or HTTP advisor is configured. Scores are fixed-weight rules, not trained models.</p>
            <p>- The welcome page "Request a demo" button was removed (it only opened the login page).</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-simpler-dashboard">
            <p class="font-medium text-slate-900">Workstation Protection: simpler dashboard organised by task.</p>
            <p>- Overview shows four big counts first (Protected, In maintenance, Needs attention, Offline), then the few PCs that need attention, each with one clear action, and big task buttons: Restart PCs, Start maintenance, Refreeze, Install protection on a PC, Get a recovery code. Buttons you may not use are hidden. Engine versions, protection types, commands and events moved into a collapsed "More details" section.</p>
            <p>- Navigation has five items: Overview, Computers (all computers, rooms and groups, recovery codes), Maintenance, Settings (policies, engine updates, protected drives, saved-data space, protection settings) and Reports and history (reports, history, approvals). The pages under the open item show as a second row. Every page keeps its address; nothing was removed.</p>
            <p>- Device Detail starts with a status card in plain words ("Protected: changes are erased at restart", "In maintenance: changes are kept until refreeze", "Needs attention", "Offline") and the few actions people use most: one main button for the state, a couple of others, a recovery code, install protection. All other actions are under "More actions". Provider lists, volumes, overlay, boot entries, integrity, history and the raw reports are in collapsed "Technical details" sections, and Microsoft UWF is only shown for a PC that actually uses it.</p>
            <p>- The Computers list shows name, status and last seen; the technical columns are one tick away. Task buttons on Overview open the list with that action already chosen. Every action still goes through the same review page, reason, approval rules and audit trail as before.</p>
            <p>- The experimental notice is one line: DMS Native Protection is experimental; test it on a spare lab PC with a full disk backup first. It is not production-ready.</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-native-install">
            <p class="font-medium text-slate-900">Workstation Protection: install DMS Native Protection from the dashboard (experimental).</p>
            <p>- Device Detail has a "DMS Native Protection" section. On a PC without it: "Check this PC" runs a read-only pre-flight check (edition, UEFI and Secure Boot, BitLocker, free space, disk health and more) and shows each check as pass, warning or fail in plain language, with an estimate of time and temporary disk space. "Install (convert this PC)" and "Install from image" are enabled only after a passing check that is less than 24 hours old.</p>
            <p>- A confirmation screen says exactly what happens: Windows is moved into a protected virtual disk, the original Windows stays on the PC as the recovery system, BitLocker must be off (DMS never turns it off), the PC restarts. You confirm in writing that you have a disk backup, that BitLocker is off and that this is experimental. Installing needs protection.manage and an approval by someone with protection.manage. With the protection setting "a second person must approve" on, you cannot approve your own request; with it off (one administrator), you approve your own request as an explicit, audited step.</p>
            <p>- After the approval the page shows a live progress bar (phase and percent) and the outcome. A failure before the protected layout was set up leaves the PC exactly as it was. For several PCs (a group, or selected rows) use "Check PC for DMS Native Protection" and "Install DMS Native Protection" in the action picker; the install can be staged in waves (N PCs every M minutes).</p>
            <p>- A PC that has DMS Native Protection offers "Recovery boot (once)" (starts the original Windows on the next boot only; protection.operate) and "Uninstall DMS Native Protection" (a reason and a second person's approval). None of these actions is available to the AI assistant.</p>
            <p>- Experimental and not production-ready: test on a spare lab PC with a full disk backup first. The engine and the agent must implement the matching jobs; until then no real PC answers them.</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-multi-provider">
            <p class="font-medium text-slate-900">Workstation Protection: multi-provider model and DMS Native Protection (experimental).</p>
            <p>- Protection now has four providers: Microsoft UWF (optional), DMS Kernel Protection (research; wire id native), DMS Native Protection (experimental; wire id vhdx) and DMS Recovery (experimental; later, not selectable yet). Policy JSON, Volume Management, the policy templates, Protected Devices, Overview and Reports show them by these names with a stability badge. Stored policies and reports keep their ids.</p>
            <p>- DMS Native Protection is the certificate-free provider: Windows boots from a protected VHDX baseline and a disposable differencing child. It is experimental and pending validation on lab devices, so it is not production-ready. BitLocker is not available with it (Microsoft does not support BitLocker on the host volume or inside a VHDX that Windows boots from).</p>
            <p>- Policy rules for vhdx: volumes (C: only), baseline.keep_versions (1 to 5), host_space (warning_free_mb, critical_free_mb and reserve_mb: space the engine holds back and releases when the host volume is critically low; 0 = off) and persistent_folders (safe user-data paths only). Overlay, file and registry exclusions, exclusion presets and persistent spaces are refused with a clear message. Starter template: "DMS Native Protection: freeze C:".</p>
            <p>- Device Detail shows a DMS Native Protection card: booted from, session, next boot, whether the next clean child is ready, baseline version and kept versions, host free space meter with warning and critical marks, child usage, boot entry consistency, last rotation and integrity. Protected Devices shows a per-provider summary. Overview and Reports count devices per provider, native-boot devices, low host space and tamper alerts.</p>
            <p>- New report-only error codes with plain-language hints and risk findings: host_volume_low_space, boot_configuration_tampered, baseline_integrity_failed, child_rotation_failed, native_boot_not_active. They are diagnostic-first: the assistant proposes collecting diagnostics and refreshing status, never a new mutating action. A device shows Protected only when the engine reports its effective state as protected.</p>
            <p>- Run php artisan migrate after updating (device_protection_states gets a nullable boot column).</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-native-phase6">
            <p class="font-medium text-slate-900">Workstation Protection: native driver protocol 3, system volume C: (Phase 6).</p>
            <p>- The native provider can now protect C: (when the device's driver reports the system_volume capability), use a disk overlay (disk_overlay capability, default 4096 MiB for C:) and persistent spaces (up to 8 per volume, 64 MiB to 1 TiB, created or deleted only while the host volume is thawed). File and registry exclusions stay refused for native. Auto and UWF validation is unchanged.</p>
            <p>- Volume Management and the review steps count the targeted devices that report no system_volume or disk_overlay capability, that have readiness problems, or that have a frozen volume (for persistent spaces). The server still sends the request; the engine decides and the refusal reason (system_volume_not_ready, layout_moved, persistent_space_requires_thawed, driver_lacks_capability) appears in plain language on the batch and device pages.</p>
            <p>- Device Detail shows, per native volume, the mode this session versus the next boot, thaw restarts remaining, overlay type and encryption, control block status (a warning on fail-safe default or read error), pass-through size and a system-volume badge, plus the system volume readiness checklist (what the engine will change; restart required), the state space and the persistent spaces. Overview and Reports count devices protected natively on C:, devices not ready, and devices with layout_moved or state_space_unavailable (both critical, shown as Error). Risk and AI treat them as risk signals; there is no new mutating AI action.</p>
            <p>- Engine &amp; Driver Releases shows the capabilities listed in driver/driver.json. Policies has a starter template "freeze C: + D: with disk overlay and a persistent space". Run php artisan migrate after updating (releases get a driver_capabilities column).</p>
            <p>- Signing reality: the native driver is the product's protection provider. Production needs an attestation-signed driver (EV certificate and Microsoft Partner Center); today's driver is test-signed and for lab VMs only.</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-native-driver">
            <p class="font-medium text-slate-900">Workstation Protection: native kernel driver provider (Phase 5).</p>
            <p>- Operators can now protect secondary volumes (D:, E:, ...) of client PCs through the DMS Freeze native kernel driver. Choose the provider (Auto, Windows UWF or Native driver) on Volume Management, in the "Change volume protection" review step and in policy JSON ("provider": "native"). Auto still prefers UWF where the edition supports it; on Windows Pro the native driver is the only option.</p>
            <p>- Native limits, enforced before anything is sent: secondary volumes only (C: is refused), RAM overlay only (disk is disabled), one overlay budget split evenly across the protected volumes (16 MiB to 16 GiB each, and the driver caps it at a quarter of the RAM), at most 16 volumes, no file or registry exclusions, no persistent spaces, no commit and no servicing mode. Changes take effect at the next restart.</p>
            <p>- The driver is test-signed and lab only: it loads only on devices where Windows test signing is on. Device Detail and Protected Devices show the driver version, protocol, test signing, control device state and attach failures, and a table per volume (driver state, overlay used and maximum with a meter, writes redirected and failed, reads served, last error). A volume in protection_failed, a critical or exhausted overlay, or test signing off while the driver is required shows a warning and counts as a risk signal; none of them can make a device look Protected.</p>
            <p>- Overview and Reports show how many devices are protected through the native driver and through UWF, the driver versions in the fleet and the devices with a failed volume. Engine &amp; Driver Releases reads driver/driver.json from an uploaded engine release zip and shows the bundled driver version, protocol and signing, with a "test-signed: lab only" badge.</p>
            <p>- The catalog has a new preset, "Workstation Protection: Native driver, freeze D:". Run php artisan migrate after updating (a release gets driver columns).</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2" id="ui-update-workstation-protection">
            <p class="font-medium text-slate-900">Workstation Protection (DMS Freeze) pages added.</p>
            <p>- New "Workstation Protection" sidebar section (desktop and mobile) with twelve pages: Overview, Protected Devices, Groups, Policies, Volume Management, Persistent Storage, Maintenance Schedules, Protection Events, Recovery Management, Engine &amp; Driver Releases, Reports &amp; Analytics and Protection Settings. It appears for users with the protection.view permission.</p>
            <p>- Device actions that change protection, restart or remove software ask for confirmation first: the review page shows the exact number of devices and takes a reason. Results show what was created, duplicated, skipped and which approvals are pending.</p>
            <p>- Device Detail has a compact Workstation Protection card. Job Detail warns when a result says the change will be discarded at restart.</p>
            <p>- The reboot_restore_mode profile list now shows full_restore_fast. The older name is still accepted so existing policies keep working.</p>
            <p>- The engine-install form (Protected Devices, Deploy engine, and the review step of a release deployment) has a new checkbox, "Allow a rollback to an older release". Without it, devices that already run a newer engine are skipped; with it, the older release is installed on them. A retired release must be activated again before it can be deployed.</p>
            <p>- Maintenance schedules and "Start maintenance now" no longer request a user lock. The current engine build refuses it, so the pages always send "no lock", and a schedule that asks for it fails when its window starts.</p>
            <p>- The Jobs page and Job Detail no longer offer "Re-run" for Workstation Protection jobs, and the server refuses such a re-run. Send the action again from Workstation Protection so its permission and approval apply.</p>
            <p>- Job Detail and the jobs API show the console password hash of a "Push console password" job as [redacted].</p>
            <p>- Engine uninstall and emergency recovery pages now say whether you may approve your own request. That depends on the Protection Settings option that stops a requester approving their own request (off by default).</p>
            <p>- The Recovery code panel on a protected device's page has "Forget stored key". Use it only when the server refused a device's new recovery key (event recovery_key_refused) because the device does not sign its requests. The next key the engine delivers is then stored. If the device does sign but its signing key expired (it was offline for a year), renew the key with php artisan dms:device-keys:renew instead: its next report then replaces the recovery key by itself.</p>
            <p>- Layout fixes: the Workstation Protection pages stay as wide as the window (the tab strip and wide tables scroll inside their own boxes), "Select all" in the device tables works, long lists have their own Previous and Next buttons, long names wrap on phones, and the pages are readable in the dark theme. Device Detail names the schedule of each maintenance run.</p>
            <p class="text-xs text-slate-500">Run php artisan migrate and npm run build after updating, and keep the Laravel scheduler running (php artisan schedule:run every minute) for maintenance schedules.</p>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700 space-y-2">
            <p class="font-medium text-slate-900">Enrollment reverted to browser-based PowerShell install flow.</p>
            <p>- One-Click Install Agent now opens the signed PowerShell script again.</p>
            <p>- GUI installer downloads are disabled until a stable GUI installer is reintroduced.</p>
            <p class="text-xs text-slate-500">Rule: when UI behavior or layout changes, update this section in the same change.</p>
        </div>
    </section>

    <section id="quick-start" class="rounded-2xl bg-white border border-slate-200 p-5 space-y-4 doc-shell">
        <div class="flex items-center justify-between gap-3">
            <h3 class="font-semibold text-lg text-slate-900">Quick Start</h3>
            <span class="doc-kbd">/admin</span>
        </div>
        <div class="grid gap-4 lg:grid-cols-2">
            <div class="doc-card rounded-xl p-4">
                <p class="font-medium text-sm mb-2">Backend (Laravel)</p>
<pre class="text-xs font-mono whitespace-pre-wrap">cd backend
copy .env.example .env
php artisan key:generate
php artisan migrate
php artisan serve</pre>
            </div>
            <div class="doc-card rounded-xl p-4">
                <p class="font-medium text-sm mb-2">Agent (.NET 8)</p>
<pre class="text-xs font-mono whitespace-pre-wrap">cd agent
dotnet restore .\src\Dms.Agent.Service\Dms.Agent.Service.csproj
dotnet publish .\src\Dms.Agent.Service\Dms.Agent.Service.csproj -c Release -r win-x64 -p:PublishSingleFile=true -o .\dist\manual-test</pre>
            </div>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700">
            Log in at <code>/admin</code>, open <strong>Enroll Devices</strong> for the PowerShell onboarding script, then use <strong>Agent Delivery</strong> for release lifecycle.
        </div>
    </section>

    <section id="project-capabilities" class="rounded-2xl bg-white border border-slate-200 p-5 space-y-4 doc-shell">
        <div class="flex items-center justify-between gap-3">
            <h3 class="font-semibold text-lg text-slate-900">Project Capabilities</h3>
            <span class="doc-kbd">What DMS Can Do</span>
        </div>
        <div class="grid gap-3 lg:grid-cols-2">
            @foreach($capabilities as $capability)
                <div class="doc-card rounded-xl p-4 text-sm text-slate-700">
                    <p class="font-semibold text-slate-900">{{ $capability['title'] }}</p>
                    <p class="mt-1">{{ $capability['meaning'] }}</p>
                    <p class="mt-2 text-xs text-slate-500">Example: {{ $capability['example'] }}</p>
                </div>
            @endforeach
        </div>
    </section>

    <section id="endpoint-intelligence" class="rounded-2xl bg-white border border-slate-200 p-5 space-y-5 doc-shell">
        <div class="flex items-center justify-between gap-3">
            <div>
                <h3 class="font-semibold text-lg text-slate-900">Endpoint Intelligence Guide</h3>
                <p class="mt-1 text-sm text-slate-600">
                    Endpoint Intelligence turns device health, risk signals, findings, incidents, and remediation into one operational workflow.
                </p>
            </div>
            <span class="doc-kbd">/admin/intelligence/*</span>
        </div>

        <div class="grid gap-4 lg:grid-cols-[1.2fr,0.8fr]">
            <div class="doc-card rounded-xl p-4 text-sm text-slate-700">
                <p class="font-semibold text-slate-900">What it is</p>
                <p class="mt-2">
                    This module is the security and self-healing layer of DMS. It watches endpoint telemetry, scores health and risk,
                    groups related events into incidents, and routes response actions through recommendation, approval, execution, and rollback.
                </p>
                <p class="mt-3 font-semibold text-slate-900">Why it matters</p>
                <div class="mt-2 space-y-2">
                    @foreach($intelligenceImportance as $item)
                        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">{{ $item }}</div>
                    @endforeach
                </div>
            </div>

            <div class="doc-example-box rounded-xl p-4">
                <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Simple Daily Use</p>
                <div class="mt-2 space-y-2">
                    @foreach($intelligenceWorkflow as $step)
                        <div class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700">{{ $step }}</div>
                    @endforeach
                </div>
            </div>
        </div>

        <div>
            <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Main Intelligence Pages</p>
            <div class="mt-3 grid gap-3 lg:grid-cols-2 xl:grid-cols-3">
                @foreach($intelligenceModules as $module)
                    <div class="doc-card rounded-xl p-4 text-sm text-slate-700">
                        <div class="flex items-start justify-between gap-3">
                            <p class="font-semibold text-slate-900">{{ $module['title'] }}</p>
                            <span class="rounded-full border border-slate-200 bg-slate-50 px-2 py-0.5 text-[11px] font-mono text-slate-500">{{ $module['path'] }}</span>
                        </div>
                        <p class="mt-2">{{ $module['meaning'] }}</p>
                    </div>
                @endforeach
            </div>
        </div>

        <div class="grid gap-4 lg:grid-cols-2">
            <div class="doc-card rounded-xl p-4 text-sm text-slate-700">
                <p class="font-semibold text-slate-900">Typical operator flow</p>
                <div class="mt-3 space-y-2">
                    <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">1. Start in <strong>Health</strong> to see overall device condition and what needs review first.</div>
                    <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">2. Move to <strong>Risk</strong> or <strong>Incidents</strong> to understand why a device is unsafe or unstable.</div>
                    <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">3. Review the proposed action in <strong>Approvals</strong> or <strong>Remediation</strong>.</div>
                    <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">4. Approve, reject, execute, or roll back based on policy, confidence, and business impact.</div>
                </div>
            </div>

            <div class="doc-card rounded-xl p-4 text-sm text-slate-700">
                <p class="font-semibold text-slate-900">Example</p>
                <div class="mt-3 space-y-2">
                    <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">A device shows malware-related findings and its risk score spikes.</div>
                    <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">Health and Risk pages surface the device as urgent.</div>
                    <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">The platform recommends actions such as isolate device or collect forensic data.</div>
                    <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">If policy requires approval, the action waits in Approvals. If allowed, it moves into Remediation execution with audit logging and rollback tracking.</div>
                </div>
            </div>
        </div>
    </section>

    <section id="workstation-protection" class="rounded-2xl bg-white border border-slate-200 p-5 space-y-5 doc-shell">
        <div class="flex items-center justify-between gap-3">
            <div>
                <h3 class="font-semibold text-lg text-slate-900">Workstation Protection (DMS Freeze)</h3>
                <p class="mt-1 text-sm text-slate-600">
                    Reboot-to-restore protection for lab and school PCs: protected volumes return to their baseline at every restart. This module shows the state devices report, sends commands to them and schedules the maintenance windows in which changes may last.
                </p>
            </div>
            <span class="doc-kbd">/admin/protection/*</span>
        </div>

        <div class="grid gap-4 lg:grid-cols-2">
            <div class="doc-card rounded-xl p-4 text-sm text-slate-700">
                <p class="font-semibold text-slate-900">Before you use it</p>
                <div class="mt-2 space-y-2">
                    <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2"><strong>Run <code>php artisan migrate</code>.</strong> The module adds its own tables and the five protection permissions; roles with super-admin receive them.</div>
                    <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2"><strong>Keep the scheduler running.</strong> Add a cron job (Linux) or Task Scheduler entry (Windows) that runs <code>php artisan schedule:run</code> every minute. Without it maintenance schedules never open a window, and a window that was missed is recorded as missed, never run late.</div>
                    <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2"><strong>Set the artifact base URL</strong> (Protection Settings) to an address client PCs can reach. Engine and package downloads use it, and a link to localhost is refused.</div>
                    <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2"><strong>Grant the permissions</strong> to the roles that need them (below). Pages and buttons hide what a user may not do.</div>
                </div>
            </div>
            <div class="doc-example-box rounded-xl p-4">
                <p class="text-xs uppercase tracking-[0.18em] text-slate-500">What is not available</p>
                <div class="mt-2 space-y-2">
                    <div class="rounded-lg border border-amber-300 bg-white px-3 py-2 text-sm text-slate-700"><strong>The native kernel driver is test-signed and lab only.</strong> It loads only where Windows test signing is on and arrives inside an engine release (driver/driver.json). It has no file or registry exclusions, commit or servicing mode: the server refuses a configuration that asks for them. Production needs an attestation-signed driver (EV certificate and Microsoft Partner Center).</div>
                    <div class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700">The native driver can protect C: on Windows 10 and 11 Pro and every other edition when the device reports the system_volume capability. Today it is test-signed (lab VMs only); production needs an attestation-signed driver.</div>
                    <div class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700">Nothing has been validated on a physical Windows machine yet. Treat first deployments as pilots on a few devices.</div>
                </div>
            </div>
        </div>

        <div>
            <p class="text-xs uppercase tracking-[0.18em] text-slate-500">The twelve pages</p>
            <div class="mt-3 grid gap-3 lg:grid-cols-2 xl:grid-cols-3">
                @foreach($protectionPages as $page)
                    <div class="doc-card rounded-xl p-4 text-sm text-slate-700">
                        <div class="flex items-start justify-between gap-3">
                            <p class="font-semibold text-slate-900">{{ $page['title'] }}</p>
                            <span class="rounded-full border border-slate-200 bg-slate-50 px-2 py-0.5 text-[11px] font-mono text-slate-500">{{ $page['path'] }}</span>
                        </div>
                        <p class="mt-2">{{ $page['meaning'] }}</p>
                        <p class="mt-2 text-xs text-slate-500">Needs: {{ $page['permission'] }}</p>
                    </div>
                @endforeach
            </div>
        </div>

        <div class="grid gap-4 lg:grid-cols-2">
            <div class="doc-card rounded-xl p-4 text-sm text-slate-700">
                <p class="font-semibold text-slate-900">Permissions</p>
                <div class="mt-2 space-y-2">
                    @foreach($protectionPermissions as $permission)
                        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2"><code>{{ $permission['slug'] }}</code>: {{ $permission['grants'] }}</div>
                    @endforeach
                </div>
            </div>
            <div class="doc-card rounded-xl p-4 text-sm text-slate-700">
                <p class="font-semibold text-slate-900">Safe operation</p>
                <div class="mt-2 space-y-2">
                    @foreach($protectionSafety as $note)
                        <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">{{ $note }}</div>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="doc-card rounded-xl p-4 text-sm text-slate-700">
            <p class="font-semibold text-slate-900">Example: update software on a protected lab</p>
            <div class="mt-2 space-y-2">
                <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">1. Add the package version on Software Packages, then create a schedule on Maintenance Schedules (target: the lab group, task: install that version, a window outside lesson time).</div>
                <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">2. Optionally add a blackout period for exam weeks. At the window each device thaws, installs, and is frozen again; the engine re-freezes it at the deadline even if this server is unreachable.</div>
                <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">3. Follow the run on the schedule's history, and on Protection Events. A device that was offline simply starts when it checks in inside the window.</div>
            </div>
        </div>
    </section>

    <section id="feature-playbooks" class="rounded-2xl bg-white border border-slate-200 p-5 space-y-4 doc-shell">
        <div class="flex items-center justify-between gap-3">
            <div>
                <h3 class="font-semibold text-lg text-slate-900">How Each Feature Works</h3>
                <p class="text-sm text-slate-600 mt-1">Use this section when you need to understand the job of a module, how the flow behaves, and what a real admin example looks like.</p>
            </div>
            <span class="doc-kbd">Examples Included</span>
        </div>

        <div class="space-y-3">
            @foreach($featureGuides as $guide)
                <details class="doc-feature-card rounded-xl p-4" @if($loop->first) open @endif>
                    <summary class="cursor-pointer list-none">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="font-semibold text-slate-900">{{ $guide['title'] }}</p>
                                <p class="mt-1 text-sm text-slate-600">{{ $guide['summary'] }}</p>
                            </div>
                            <div class="flex flex-wrap gap-2 text-[11px]">
                                @foreach($guide['paths'] as $path)
                                    <span class="rounded-full border border-slate-200 bg-slate-50 px-2.5 py-1 font-mono text-slate-600">{{ $path }}</span>
                                @endforeach
                            </div>
                        </div>
                    </summary>

                    <div class="mt-4 grid gap-4 lg:grid-cols-[minmax(0,1.6fr),minmax(260px,1fr)]">
                        <div>
                            <p class="text-xs uppercase tracking-[0.18em] text-slate-500">How It Works</p>
                            <div class="mt-2 space-y-2">
                                @foreach($guide['works'] as $item)
                                    <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">{{ $item }}</div>
                                @endforeach
                            </div>
                        </div>

                        <div class="doc-example-box rounded-xl p-4">
                            <p class="text-xs uppercase tracking-[0.18em] text-slate-500">Example</p>
                            <p class="mt-2 text-sm font-semibold text-slate-900">{{ $guide['example_title'] }}</p>
                            <div class="mt-2 space-y-2">
                                @foreach($guide['example_steps'] as $step)
                                    <div class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700">{{ $step }}</div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </details>
            @endforeach
        </div>
    </section>


    <section id="admin-functions" class="rounded-2xl bg-white border border-slate-200 p-5 space-y-4 doc-shell">
        <h3 class="font-semibold text-lg text-slate-900">Admin Function Map</h3>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left border-b text-slate-500">
                        <th class="py-2">Page</th>
                        <th class="py-2">Purpose</th>
                        <th class="py-2">Key Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="border-b align-top"><td class="py-2 font-medium">Enroll Devices</td><td class="py-2">Primary enrollment workflow page</td><td class="py-2">Generate token, view steps, onboard Windows devices</td></tr>
                    <tr class="border-b align-top"><td class="py-2 font-medium">Overview</td><td class="py-2">Fleet health dashboard</td><td class="py-2">KPI monitoring, security status, key rotation, recent activity</td></tr>
                    <tr class="border-b align-top"><td class="py-2 font-medium">Devices</td><td class="py-2">Device management and live diagnostics</td><td class="py-2">Search, status tracking, re-enroll, detailed runtime data</td></tr>
                    <tr class="border-b align-top"><td class="py-2 font-medium">Groups</td><td class="py-2">Targeting and segmentation</td><td class="py-2">Create groups, assign members for rollout scope</td></tr>
                    <tr class="border-b align-top"><td class="py-2 font-medium">Application Management</td><td class="py-2">Software package lifecycle</td><td class="py-2">Create versions, assign/uninstall by target scope</td></tr>
                    <tr class="border-b align-top"><td class="py-2 font-medium">Policy Center</td><td class="py-2">Policy authoring and governance</td><td class="py-2">Policies, catalog presets, categories, apply/remove mode versioning</td></tr>
                    <tr class="border-b align-top"><td class="py-2 font-medium">Jobs</td><td class="py-2">Remote execution workflow</td><td class="py-2">Queue install/uninstall/policy jobs and track outcomes</td></tr>
                    <tr class="border-b align-top"><td class="py-2 font-medium">Deployment Center</td><td class="py-2">Delivery tooling</td><td class="py-2">Agent Delivery workflows</td></tr>
                    <tr class="border-b align-top"><td class="py-2 font-medium">Settings</td><td class="py-2">System-wide operational controls</td><td class="py-2">Kill switch, retries, backoff, allowlist, signature bypass, enrollment token</td></tr>
                    <tr class="border-b align-top"><td class="py-2 font-medium">Access Control</td><td class="py-2">Role and permission management</td><td class="py-2">Create users, assign roles, restrict module access</td></tr>
                    <tr class="border-b align-top"><td class="py-2 font-medium">Notes</td><td class="py-2">Internal operator knowledge base</td><td class="py-2">Store pinned runbooks, change notes, and support reminders</td></tr>
                    <tr class="border-b align-top"><td class="py-2 font-medium">Docs</td><td class="py-2">Operational documentation hub</td><td class="py-2">Feature guide, API reference, runbooks, and update log</td></tr>
                    <tr class="align-top"><td class="py-2 font-medium">Audit Logs</td><td class="py-2">Forensic trail</td><td class="py-2">Review immutable admin and device action history</td></tr>
                </tbody>
            </table>
        </div>
    </section>

    <section id="agent-lifecycle" class="rounded-2xl bg-white border border-slate-200 p-5 space-y-4 doc-shell">
        <h3 class="font-semibold text-lg text-slate-900">Agent Lifecycle</h3>
        <div class="grid gap-3 md:grid-cols-2 lg:grid-cols-4 text-sm">
            <div class="doc-card rounded-xl p-4"><p class="font-medium">1) Enroll</p><p class="text-slate-600 mt-1">Generate token and run installer from Windows PowerShell as Administrator.</p></div>
            <div class="doc-card rounded-xl p-4"><p class="font-medium">2) Check-in</p><p class="text-slate-600 mt-1">Agent polls and receives signed commands with replay protection.</p></div>
            <div class="doc-card rounded-xl p-4"><p class="font-medium">3) Execute</p><p class="text-slate-600 mt-1">Handlers run package/policy actions under safety controls.</p></div>
            <div class="doc-card rounded-xl p-4"><p class="font-medium">4) Report</p><p class="text-slate-600 mt-1">Job results and compliance states are reported to backend.</p></div>
        </div>
        <p class="text-xs text-slate-600">Service path: <code>C:\Program Files\DMS Agent\Dms.Agent.Service.exe</code></p>
    </section>

    <section id="api-reference" class="rounded-2xl bg-white border border-slate-200 p-5 space-y-4 doc-shell">
        <h3 class="font-semibold text-lg text-slate-900">API Reference (Core)</h3>
        <div class="grid gap-4 lg:grid-cols-2">
            <div class="doc-card rounded-xl p-4">
                <p class="text-xs uppercase text-slate-500">Device APIs</p>
<pre class="text-xs font-mono whitespace-pre-wrap mt-2">POST /api/v1/device/enroll
POST /api/v1/device/heartbeat
POST /api/v1/device/checkin
POST /api/v1/device/behavior-log
GET  /api/v1/device/keyset
GET  /api/v1/device/policies
POST /api/v1/device/job-ack
POST /api/v1/device/job-result
POST /api/v1/device/compliance-report
GET  /api/v1/device/packages/{id}/download-meta</pre>
            </div>
            <div class="doc-card rounded-xl p-4">
                <p class="text-xs uppercase text-slate-500">Branch relay APIs (relay-signed)</p>
<pre class="text-xs font-mono whitespace-pre-wrap mt-2">POST /api/v1/relay/enroll      one-time token, binds the relay's Ed25519 key
POST /api/v1/relay/heartbeat   X-DMS-Relay-{Id,Timestamp,Nonce,Signature}

Delayed device requests (job-ack, job-result, compliance-report,
behavior-log, heartbeat, checkin) carry X-DMS-Relayed: 1 plus
X-DMS-Relay-{Id,Received-At,Signature}. See docs/strategy/AGENT_GATEWAY.md 7.</pre>
            </div>
            <div class="doc-card rounded-xl p-4">
                <p class="text-xs uppercase text-slate-500">Admin APIs (Sanctum)</p>
<pre class="text-xs font-mono whitespace-pre-wrap mt-2">POST /api/v1/auth/login
GET  /api/v1/auth/me
POST /api/v1/auth/logout
GET/PATCH /api/v1/admin/devices
GET/POST  /api/v1/admin/groups
GET/POST  /api/v1/admin/packages
GET/POST  /api/v1/admin/policies
GET/POST  /api/v1/admin/jobs
GET       /api/v1/admin/audit-logs</pre>
            </div>
        </div>
        <div class="doc-card rounded-xl p-4 text-sm text-slate-700">
            <p class="font-medium text-slate-900">Example API flow</p>
            <p class="mt-2">A new endpoint enrolls through <code>POST /api/v1/device/enroll</code>, checks in through <code>POST /api/v1/device/checkin</code>, uploads behavior telemetry through <code>POST /api/v1/device/behavior-log</code>, acknowledges work through <code>POST /api/v1/device/job-ack</code>, then reports the final result through <code>POST /api/v1/device/job-result</code>.</p>
        </div>
    </section>

    <section id="security-ops" class="rounded-2xl bg-white border border-slate-200 p-5 space-y-4 doc-shell">
        <h3 class="font-semibold text-lg text-slate-900">Security and Operations</h3>
        <div class="grid gap-4 lg:grid-cols-3 text-sm">
            <div class="doc-card rounded-xl p-4">
                <p class="font-medium">Command Integrity</p>
                <p class="text-slate-600 mt-1">Ed25519-signed envelopes plus nonce and sequence replay protection.</p>
            </div>
            <div class="doc-card rounded-xl p-4">
                <p class="font-medium">Safe Execution</p>
                <p class="text-slate-600 mt-1"><code>run_command</code> is restricted and script hash allowlist is enforced.</p>
            </div>
            <div class="doc-card rounded-xl p-4">
                <p class="font-medium">Kill Switch</p>
                <p class="text-slate-600 mt-1">Pause dispatch globally from <code>Settings</code> -> <code>Operations Controls</code>.</p>
            </div>
        </div>
    </section>

    <section id="troubleshooting" class="rounded-2xl bg-white border border-slate-200 p-5 space-y-3 doc-shell">
        <h3 class="font-semibold text-lg text-slate-900">Troubleshooting</h3>
        <div class="grid gap-3">
            <div class="rounded border border-amber-200 bg-amber-50 px-3 py-2 text-sm">If agent install says file not found, rebuild release so updated installer scripts are included.</div>
            <div class="rounded border border-amber-200 bg-amber-50 px-3 py-2 text-sm">If enrollment token is missing/invalid, regenerate token and rerun script as Administrator.</div>
            <div class="rounded border border-amber-200 bg-amber-50 px-3 py-2 text-sm">If installer URL fails from client, use LAN IP or DNS host reachable from target machine.</div>
            <div class="rounded border border-amber-200 bg-amber-50 px-3 py-2 text-sm">If agent autobuild fails, verify .NET SDK 10.x (x64) is installed on the build host.</div>
            <div class="rounded border border-amber-200 bg-amber-50 px-3 py-2 text-sm">If auto-build fails with disk errors, free space or reduce publish footprint.</div>
        </div>
    </section>

    <section id="runbooks" class="rounded-2xl bg-white border border-slate-200 p-5 space-y-3 doc-shell">
        <h3 class="font-semibold text-lg text-slate-900">Embedded Runbooks</h3>
        <details class="rounded-lg border border-slate-200 p-3 bg-slate-50" open>
            <summary class="font-medium cursor-pointer">Operations Runbook</summary>
            <pre class="mt-3 text-xs whitespace-pre-wrap font-mono">{{ $operationsRunbook }}</pre>
        </details>
        <details class="rounded-lg border border-slate-200 p-3 bg-slate-50">
            <summary class="font-medium cursor-pointer">Architecture</summary>
            <pre class="mt-3 text-xs whitespace-pre-wrap font-mono">{{ $architectureDoc }}</pre>
        </details>
        <details class="rounded-lg border border-slate-200 p-3 bg-slate-50">
            <summary class="font-medium cursor-pointer">Functions Guide (Raw)</summary>
            <pre class="mt-3 text-xs whitespace-pre-wrap font-mono">{{ $functionsGuide }}</pre>
        </details>
        <details class="rounded-lg border border-slate-200 p-3 bg-slate-50">
            <summary class="font-medium cursor-pointer">Docs Maintenance Policy</summary>
            <pre class="mt-3 text-xs whitespace-pre-wrap font-mono">{{ $docsPolicy }}</pre>
        </details>
    </section>

    <section id="sources" class="rounded-2xl bg-white border border-slate-200 p-5 space-y-2 doc-shell">
        <h3 class="font-semibold text-lg text-slate-900">Documentation Source Files</h3>
        <p class="text-sm text-slate-600">Update these files whenever features or workflows change:</p>
<pre class="text-xs font-mono whitespace-pre-wrap bg-slate-50 border border-slate-200 rounded-lg p-3">docs/FUNCTIONS_GUIDE.md
docs/runbooks/operations.md
docs/architecture/architecture.md
docs/DOCS_MAINTENANCE_POLICY.md
backend/resources/views/admin/docs.blade.php</pre>
    </section>
</x-admin-layout>
