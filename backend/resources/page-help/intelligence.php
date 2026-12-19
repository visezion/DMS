<?php

return [

    // ---------------------------------------------------------------- Endpoint Intelligence

    'admin.intelligence.health' => [
        'purpose' => 'Shows which devices are healthy and which need attention first, and whether the data behind the scores is fresh enough to trust.',
        'actions' => [
            'Open Risk Dashboard, Open Approvals, Open Remediation and Ask AI Assistant: buttons in the page header that jump to those pages.',
            'Open device (in the Review First table): opens the health detail of that device.',
            'Open device detail (on a finding card): opens the health detail of the device the finding belongs to.',
            'Ask AI Assistant (in the High-priority alerts section): opens the assistant.',
            'The workflow panel under the header suggests the next page to visit; it only shows links you have permission for.',
        ],
        'sees' => [
            'In Modern view: a stage dial at the top (Detect to Control) showing where you are; on Approvals, one card per waiting request with a filling time ring and Approve/Reject buttons.',
            'Header chips: average health score of the fleet, number of devices needing attention, and the stale threshold in minutes.',
            'Summary cards: Healthy Devices, Needs Review (warning plus degraded plus critical), Critical Devices, Pending Actions (approvals and remediation plans waiting).',
            'Health bands: Healthy, Warning, Degraded, Critical, each with a device count. Critical and degraded are the ones to look at first.',
            'Data Freshness: how old the newest health score, risk score and active finding are, with counts of stale and missing devices.',
            'Review First table: Device, Score, Status (band), Updated and Action for the least healthy devices.',
            'High-priority alerts: findings with type, device (or Fleet scope), severity, confidence and when last seen.',
        ],
        'know' => [
            'Needs the View health scores permission. The page only reads data; nothing here changes a device.',
            'Scores are only as good as the last check-in. A device with stale or missing data can look better or worse than it really is.',
            'The score and risk engine is a built-in calculation over the telemetry the agent reports. It is not a guarantee that a device is safe.',
        ],
        'related' => [
            ['Risk dashboard', 'admin.intelligence.risk'],
            ['Incidents', 'admin.intelligence.incidents'],
            ['Remediation', 'admin.intelligence.remediation'],
            ['AI assistant', 'admin.intelligence.assistant'],
        ],
    ],

    'admin.intelligence.health.device' => [
        'purpose' => 'Shows the health score, risk score and signal recency of one device, and the factors that pulled the score down.',
        'actions' => [
            'Telemetry Detail (header button and link): opens the stored telemetry of this device.',
            'Executive Summary (header button and link): opens the short summary page for this device.',
        ],
        'sees' => [
            'Stat tiles: Health Score, Health Band, Risk Score and Failure Risk (predicted failure risk). N/A means no score exists yet.',
            'Intelligence Freshness: how long ago health, risk and the newest active finding were recorded for this device, plus the stale threshold.',
            'Top Contributors: each factor that lowered the score, with the observed value and the points it cost (shown as a minus number).',
            'Recent Findings: findings for this device with severity and when they were last seen.',
        ],
        'know' => [
            'Needs the View health scores permission. Read-only page.',
            'If there is no contributor breakdown yet, the device has not been scored; check that it checks in regularly.',
        ],
        'related' => [
            ['Fleet health', 'admin.intelligence.health'],
            ['Risk dashboard', 'admin.intelligence.risk'],
            ['Incidents', 'admin.intelligence.incidents'],
        ],
    ],

    'admin.intelligence.telemetry.device' => [
        'purpose' => 'Shows the latest telemetry stored for one device: identity, the metrics that feed the scores and the full collected payload.',
        'actions' => [
            'Device Health, Executive Summary and AI Assistant: header buttons that open those pages.',
            'The chip row links jump down the page to each telemetry section, Collector Metadata (when present) and Raw Snapshot.',
        ],
        'sees' => [
            'Snapshot line: the time of the stored snapshot, or the time of a live preview, and the number of recent behavior events.',
            'Notice at the top: if no stored snapshot exists yet, the page shows a live preview built from the latest check-in instead.',
            'Collector chip: appears when the Windows telemetry collector reported an error.',
            'Identity: hostname, serial number, manufacturer, model, Windows edition and build, BIOS version, physical location. Missing values read Not provided.',
            'Derived Metrics: CPU, memory, free disk, failed logins in 24 hours, patch gap, external connections, process count and installed software count. N/A means not reported.',
            'Agent Payload and Windows Telemetry sections: the stored data as plain JSON text (runtime diagnostics, UWF status, inventory, behavior summary, event logs, security posture, network and so on).',
            'Raw Snapshot: the complete stored payload.',
        ],
        'know' => [
            'Needs the View health scores permission. Read-only.',
            'The raw data can be long and may contain hostnames, usernames and network details. Share screenshots with care.',
        ],
        'related' => [
            ['Fleet health', 'admin.intelligence.health'],
            ['AI assistant', 'admin.intelligence.assistant'],
        ],
    ],

    'admin.intelligence.executive' => [
        'purpose' => 'A short summary of one device: health, risk, open findings, its current incident and recent response actions. Useful for handovers and reports.',
        'actions' => [
            'Telemetry Detail (header button and link): opens the stored telemetry of this device.',
        ],
        'sees' => [
            'In Modern view: a stage dial at the top (Detect to Control) showing where you are; on Approvals, one card per waiting request with a filling time ring and Approve/Reject buttons.',
            'Stat tiles: Device name, Health score, Risk score and number of Open Findings.',
            'Current Incident: the title and summary of the open correlated incident, or a note that the device has none.',
            'Finding list under the incident: each finding summary with its severity.',
            'Recent Action Outcomes: remediation actions that ran for this device, with status, job reference and age.',
        ],
        'know' => [
            'Needs the View health scores permission. Read-only.',
            'The summary is built from stored scores and findings. It is a snapshot; check the freshness on the device health page before relying on it.',
        ],
        'related' => [
            ['Fleet health', 'admin.intelligence.health'],
            ['Risk dashboard', 'admin.intelligence.risk'],
            ['Incidents', 'admin.intelligence.incidents'],
        ],
    ],

    'admin.intelligence.risk' => [
        'purpose' => 'Shows which devices and findings are risky, why, and what to review first, then leads on to incidents, approvals or remediation.',
        'actions' => [
            'Open Health, Open Incidents, Open Approvals and Open Remediation: header buttons that jump to those pages.',
            'Open device and Executive summary (per device or finding): open that device health page or its summary.',
            'Open Incidents (in the Current risk queue): opens the incident list.',
        ],
        'sees' => [
            'In Modern view: a stage dial at the top (Detect to Control) showing where you are; on Approvals, one card per waiting request with a filling time ring and Approve/Reject buttons.',
            'Header chips: average fleet risk, latest risk update and the stale threshold.',
            'Summary cards: Open Findings, High Priority (high and critical findings), Devices At Risk, Data Gaps (stale plus missing risk scores).',
            'Risk review checklist: a four step reminder (check freshness, start with high and critical, open the device, move to approvals or remediation).',
            'Risk Freshness: latest risk update, stale risk devices and missing risk scores.',
            'Highest risk devices: device name, ID, risk score and age. Unknown device record means the ID no longer matches a device.',
            'Current risk queue table: Finding, Priority (severity), Status, Device and Action.',
        ],
        'know' => [
            'Needs the View risk scores permission. Read-only.',
            'Data Gaps lower your confidence in the numbers: a device with no recent score is not necessarily safe.',
            'A finding with no linked device shows No linked action; there is nothing to open for it.',
        ],
        'related' => [
            ['Fleet health', 'admin.intelligence.health'],
            ['Incidents', 'admin.intelligence.incidents'],
            ['Approvals', 'admin.intelligence.approvals'],
            ['Remediation', 'admin.intelligence.remediation'],
        ],
    ],

    'admin.intelligence.incidents' => [
        'purpose' => 'Groups related findings into incidents so you can follow one event from cause to response instead of reading isolated alerts.',
        'actions' => [
            'Open Risk, Open Health, Open Approvals and Open Remediation: header buttons that jump to those pages.',
            'Open timeline (on each incident): shows the ordered events of that incident.',
        ],
        'sees' => [
            'In Modern view: a stage dial at the top (Detect to Control) showing where you are; on Approvals, one card per waiting request with a filling time ring and Approve/Reject buttons.',
            'Summary cards: Open Incidents, Critical, Timelines Built (tracked timeline events) and Open Findings that may feed incidents.',
            'Simple incident workflow: start with critical incidents, read the summary, open the timeline, then move to remediation if needed.',
            'Incident queue: title, severity, status, a plain-language summary, confidence and when it was opened.',
            'No summary available means the incident has not had a narrative built yet.',
        ],
        'know' => [
            'Needs the View incidents permission. Read-only.',
            'Incidents are produced by the built-in correlation of findings. Confidence is an estimate, not proof.',
        ],
        'related' => [
            ['Risk dashboard', 'admin.intelligence.risk'],
            ['Approvals', 'admin.intelligence.approvals'],
            ['Remediation', 'admin.intelligence.remediation'],
        ],
    ],

    'admin.intelligence.incidents.timeline' => [
        'purpose' => 'Lists, in the order they happened, the events attached to one incident and the summaries generated for it.',
        'actions' => [
            'This page has no buttons. Use the browser back button or the sidebar to return to the incident list.',
        ],
        'sees' => [
            'Stat tiles: Severity, Confidence, Status and the primary Device of the incident.',
            'Event Timeline: each event type, who caused it (a user name or system), the time, and a risk delta number. Evidence is shown as plain JSON when stored.',
            'Narrative Versions: generated summaries of the incident, numbered by version, with the time each was generated.',
        ],
        'know' => [
            'Needs the View incidents permission. Read-only.',
            'If no events or narratives are attached, the incident has not been built out yet; this is normal for new incidents.',
        ],
        'related' => [
            ['Incidents', 'admin.intelligence.incidents'],
            ['Risk dashboard', 'admin.intelligence.risk'],
            ['Remediation', 'admin.intelligence.remediation'],
        ],
    ],

    'admin.intelligence.assistant' => [
        'purpose' => 'Lets you ask questions about your endpoints and get an answer built from current health, risk, incident and approval data, with likely causes and suggested next steps.',
        'actions' => [
            'Ask Assistant: sends your question. Mode, Device, Group and Package narrow what the answer is about; leave them empty for fleet scope.',
            'Mode: Investigate, Explain, Recommend or Guided Fix. It changes the style of the answer.',
            'Quick prompt buttons: fill the question box with a ready-made question.',
            'New Chat and Start Fresh: begin an empty conversation.',
            'Conversations list: reopens an earlier conversation.',
            'Header buttons Open Risk, Open Approvals and Open Remediation, and the links in the side panel, jump to those pages.',
        ],
        'sees' => [
            'In Modern view: a stage dial at the top (Detect to Control) showing where you are; on Approvals, one card per waiting request with a filling time ring and Approve/Reject buttons.',
            'Header chips: message count, open incidents, pending approvals, and Rule-based mode when no AI model is configured.',
            'Summary cards: sessions in the last 24 hours, stored messages, devices with scores, open findings.',
            'Active scope line: the device, group, package or Fleet scope the chat is using.',
            'Conversation output: your messages and the assistant answers with time stamps, and citations when the answer lists them.',
            'Workflow box in the side panel: the suggested order of steps (explain, check risk, approve, remediate).',
        ],
        'know' => [
            'Needs the Use the guided assistant permission.',
            'Without an AI model the assistant answers from fixed rules and stored data. It still works, but it is less flexible. The model is set under Settings, Integrations.',
            'The assistant only recommends. It does not run remediation, approve anything or change a device from this page.',
            'Answers can be wrong or incomplete. Check the cited data before acting on a recommendation.',
            'Answers are written in English, also on the Turkish page. The headings and labels around them follow your language.',
        ],
        'related' => [
            ['Fleet health', 'admin.intelligence.health'],
            ['Risk dashboard', 'admin.intelligence.risk'],
            ['Approvals', 'admin.intelligence.approvals'],
            ['Remediation', 'admin.intelligence.remediation'],
        ],
    ],

    'admin.intelligence.approvals' => [
        'purpose' => 'The human checkpoint for higher-impact response requests. Each pending request waits here until a person approves or rejects it.',
        'actions' => [
            'Approve (on a pending row): approves the request; a short message confirms it and the list reloads.',
            'Reject (on a pending row): rejects it with the note Rejected from approval center.',
            'Decide on the change ticket / Decided in: requests with their own decision flow (Helpdesk changes, protection, privileged policies and jobs, Directory and Automation requests) are decided on their own page, which the row names or links to.',
        ],
        'sees' => [
            'In Modern view: a stage dial at the top (Detect to Control) showing where you are; on Approvals, one card per waiting request with a filling time ring and Approve/Reject buttons.',
            'Metric cards at the top: live counts from Endpoint Intelligence.',
            'Table columns: Request (type and reason), Risk level, Status, Expires (time left or none) and Action.',
            'The latest 40 requests, waiting ones first. Only pending rows that can be decided here show buttons; other rows are history.',
            'A message under the table after each click (or the reason it was refused).',
        ],
        'know' => [
            'Needs the Approve remediation permission.',
            'Protection approvals cannot be decided here. They have their own permission and password confirmation and are refused by this page; use the protection area instead.',
            'The list shows the latest 40 requests. Approve and Reject act immediately, with no confirmation question.',
            'Workflow approvals from Automation are decided on the run page, not here.',
        ],
        'related' => [
            ['Remediation', 'admin.intelligence.remediation'],
            ['Action history', 'admin.intelligence.actions'],
            ['Risk dashboard', 'admin.intelligence.risk'],
            ['Automation', 'admin.automation.index'],
        ],
    ],

    'admin.intelligence.remediation' => [
        'purpose' => 'The queue of remediation plans. Validate a plan, approve it if it needs a person, execute it, and roll an action back if it caused trouble.',
        'actions' => [
            'Validate (on a plan): checks that the plan actions are still in a runnable state. Shown unless the plan is running.',
            'Approve (on a plan waiting for approval): records the human approval.',
            'Execute (on an approved or validated plan): runs the plan. Actions that fail the safety checks are marked blocked instead of running.',
            'Rollback (on a recent result): records a rollback request for that action.',
            'View full action list and View output log: expand the details of a plan or result.',
            'Open live request output: shows the server answer of the last Validate, Approve, Execute or Rollback click.',
            'Header buttons: Open Approvals, Action History, Risk and Autonomy.',
        ],
        'sees' => [
            'In Modern view: a stage dial at the top (Detect to Control) showing where you are; on Approvals, one card per waiting request with a filling time ring and Approve/Reject buttons.',
            'Summary cards: Plans Total, Pending Approval, Executing, Rollbacks Available.',
            'Plan card: plan ID, status badge, risk level, number of actions and targets, age, and a Next Step hint.',
            'Status colors: amber is pending approval, blue is queued or running, green is approved or validated, red is failed or rejected.',
            'Main Actions: the first action types of the plan; the full list is under View full action list.',
            'Recent Results: action ID, result status, job ID and age, with an output log when one exists.',
        ],
        'know' => [
            'Needs the View remediation plans permission to see the page. The Approve, Execute and Rollback requests are checked again on the server.',
            'A plan that requires approval cannot run until it is approved. Workstation protection actions are handed to the protection module, which applies its own approvals and rules.',
            'Rollback is limited: it works only when the device reported a rollback hint for that action. Otherwise the request is only recorded as requested.',
            'Protection and freeze actions are refused as rollback targets here.',
            'Buttons act at once with no confirmation question. Do not click repeatedly while a plan shows executing.',
        ],
        'related' => [
            ['Approvals', 'admin.intelligence.approvals'],
            ['Action history', 'admin.intelligence.actions'],
            ['Autonomy', 'admin.intelligence.autonomy'],
            ['Risk dashboard', 'admin.intelligence.risk'],
        ],
    ],

    'admin.intelligence.actions' => [
        'purpose' => 'An audit-style history of remediation outcomes: what ran, what failed and what was rolled back.',
        'actions' => [
            'Header buttons Open Remediation, Open Approvals, Open Risk and Open Incidents jump to those pages.',
            'View evidence (on a result): expands the evidence stored with the result.',
        ],
        'sees' => [
            'In Modern view: a stage dial at the top (Detect to Control) showing where you are; on Approvals, one card per waiting request with a filling time ring and Approve/Reject buttons.',
            'Summary cards: Completed Actions, Failed Actions, Rollback Records and Successful Results.',
            'Execution Results: action ID, status, job ID, exit code and when it finished.',
            'Rollback Records: the rollback action type, the result it belongs to, its status, age and the arguments used.',
            'n/a means the value was not reported.',
        ],
        'know' => [
            'Needs the View remediation plans permission. Read-only.',
            'Failed actions may need manual review or a rollback from the Remediation page.',
            'A rollback record with status requested only means someone asked for it; it does not prove the change was undone.',
        ],
        'related' => [
            ['Remediation', 'admin.intelligence.remediation'],
            ['Approvals', 'admin.intelligence.approvals'],
            ['Incidents', 'admin.intelligence.incidents'],
        ],
    ],

    'admin.intelligence.autonomy' => [
        'purpose' => 'Sets how much the platform may do on its own for remediation, per scope. This feature is marked experimental.',
        'actions' => [
            'Save Policy: creates or updates the policy for the chosen Scope Type and Scope ID. A message at the top of the page says whether it was saved. For Device and Group the Scope ID must be the ID of an existing one.',
            'Scope Type: Global, Tenant, Group or Device. Scope ID is required for everything except Global.',
            'Autonomy Level: Off, Advisory, Semi Auto or Auto.',
            'Maximum parallel actions: how many actions may run at the same time (1 to 100, default 5).',
            'Header buttons: Open Remediation, Approvals, Action History and Ask AI Assistant.',
        ],
        'sees' => [
            'In Modern view: a stage dial at the top (Detect to Control) showing where you are; on Approvals, one card per waiting request with a filling time ring and Approve/Reject buttons.',
            'Summary cards: Policies Total, Active Policies, Global Policies, Queued Remediation.',
            'Level guide: Off means no autonomous action. Advisory means recommend only, the operator decides. Semi Auto lets some actions progress with tighter controls. Auto lets the platform act within the policy.',
            'Current Policies: scope and ID, level, active or inactive, max parallel actions and last update.',
        ],
        'know' => [
            'Needs the Manage AI autonomy level permission. The Experimental badge is shown because this feature is not proven in production.',
            'This page saves the setting only. It does not run anything by itself. Actions are still limited by plan approvals and the safety checks of the remediation flow.',
            'Advisory is the safe starting level. Raise it only after you have watched the results on the Remediation and Action History pages.',
            'The separate Autonomous Response pages have their own, more detailed policies.',
        ],
        'related' => [
            ['Remediation', 'admin.intelligence.remediation'],
            ['Approvals', 'admin.intelligence.approvals'],
            ['Action history', 'admin.intelligence.actions'],
            ['Autonomous decisions', 'admin.intelligence.autonomous.decisions'],
        ],
    ],

    // ---------------------------------------------------------------- Autonomous Response (experimental)

    'admin.intelligence.autonomous.decisions' => [
        'purpose' => 'Lists the decisions the autonomous response engine has produced and lets you approve, reject, execute or roll them back. This feature is marked experimental.',
        'actions' => [
            'Approve and Reject (on pending approval decisions): approve sets the decision to approved. Reject marks it rejected.',
            'Execute (on approved or generated decisions): runs the decision through the remediation pipeline.',
            'Rollback (on executed or failed decisions that have an execution reference): requests a rollback.',
            'Trigger link: opens the decision detail page.',
            'The tabs Decisions, Policies, Mappings, Catalog and Simulation switch between the Autonomous Response pages.',
            'The list can be filtered with status, decision_mode and recommended_action in the address bar.',
        ],
        'sees' => [
            'Badges: Experimental, and Rule-based mode (no AI model configured) when no remote model is set up.',
            'Stat tiles: Pending Approval, Auto Executed in 24 hours, Failed in 24 hours, Rolled Back in 7 days.',
            'Table columns: Trigger (and device hostname or fleet), Action recommended (manual_review when none), Confidence, Mode, Status and Actions.',
            'Pages of 20 decisions, newest first.',
        ],
        'know' => [
            'Viewing needs the View autonomous actions permission. Approve and Reject need the Approve autonomous actions permission. Execute and Rollback need the Run autonomous actions permission.',
            'Experimental. It has not been verified on real devices in production, so treat Auto modes with care and start with approval required.',
            'Buttons act at once with no confirmation question. Executing creates real remediation work.',
            'With no AI model, confidence and rationale come from fixed rules, not from a learned model.',
        ],
        'related' => [
            ['Policies', 'admin.intelligence.autonomous.policies'],
            ['Mappings', 'admin.intelligence.autonomous.mappings'],
            ['Action catalog', 'admin.intelligence.autonomous.catalog'],
            ['Simulation', 'admin.intelligence.autonomous.simulate'],
        ],
    ],

    'admin.intelligence.autonomous.decisions.show' => [
        'purpose' => 'Shows why one autonomous decision was made: the rationale, the confidence evidence and what happened when it ran. This feature is marked experimental.',
        'actions' => [
            'This page is read-only and has no approve or execute buttons. Use the Decisions tab to act on it.',
            'The tabs at the top switch to the other Autonomous Response pages.',
        ],
        'sees' => [
            'Title: the recommended action (manual_review when none), with the trigger source, status and confidence.',
            'Rationale: the reasoning text stored with the decision.',
            'Execution Context: the input data the engine used, as plain JSON.',
            'Confidence Evidence: each factor with its weight and value, and notes when present.',
            'Execution Results: each action name and its status, with the command payload when stored.',
        ],
        'know' => [
            'Needs the View autonomous actions permission.',
            'Experimental. The confidence number is the engine estimate, not a guarantee that the action is correct or safe.',
            'No evidence factors recorded or no execution records simply means nothing has been recorded yet.',
        ],
        'related' => [
            ['Autonomous decisions', 'admin.intelligence.autonomous.decisions'],
            ['Policies', 'admin.intelligence.autonomous.policies'],
            ['Action catalog', 'admin.intelligence.autonomous.catalog'],
        ],
    ],

    'admin.intelligence.autonomous.policies' => [
        'purpose' => 'Defines when autonomous response may act: scope, trigger, minimum risk and confidence, rate limits and which actions are allowed. This feature is marked experimental.',
        'actions' => [
            'Save Policy (Create Policy form): adds a policy with a name, scope type and ID, trigger type, autonomy mode, minimum risk score, minimum confidence, max actions per hour and cooldown minutes.',
            'Allowed Actions and Blocked Actions: pick actions from the catalog (hold Ctrl to select several).',
            'Require rollback plan: only lets eligible actions run when a rollback exists.',
            'Enabled: turns the policy on or off.',
            'Update (on each existing policy): saves the changes made in that row.',
        ],
        'sees' => [
            'Autonomy mode values: Recommend Only, Approval Required, Auto Execute.',
            'Scope types: Global, Tenant, Group, Device, Incident Type, Finding Type.',
            'A Group or Device scope needs the ID of a group or device that exists in DMS; an ID that does not exist is refused with a message under the field. Global needs no ID.',
            'Current Policies: one editable form per policy, with allow and block tags for its actions.',
            'Badges: Experimental, and Rule-based mode when no AI model is configured.',
        ],
        'know' => [
            'Viewing needs the View autonomous actions permission. Saving and updating need the Manage autonomous response permission.',
            'Experimental. Auto Execute lets the engine act without a person; use it only for low-impact actions and keep Approval Required as the default.',
            'The update form keeps the allowed and blocked actions that were already stored; to change them, review the saved tags after updating.',
            'Rate limits (max per hour, cooldown) are the main brake against repeated actions.',
        ],
        'related' => [
            ['Autonomous decisions', 'admin.intelligence.autonomous.decisions'],
            ['Mappings', 'admin.intelligence.autonomous.mappings'],
            ['Action catalog', 'admin.intelligence.autonomous.catalog'],
            ['Simulation', 'admin.intelligence.autonomous.simulate'],
        ],
    ],

    'admin.intelligence.autonomous.mappings' => [
        'purpose' => 'Maps findings and incidents to candidate response actions, with a priority, so the engine knows what to propose. This feature is marked experimental.',
        'actions' => [
            'Save Mapping (Create Mapping form): adds a mapping with a name, trigger type, minimum risk score, severity range, priority and up to three candidate actions.',
            'Candidate actions: choose an action from the catalog for each slot and give it a priority.',
            'Enabled: turns the mapping on or off.',
            'Update Mapping (on each existing mapping): saves the changes made in that row.',
        ],
        'sees' => [
            'Fields: minimum and maximum severity (for example low, medium, high), minimum and optional maximum risk score (0 to 100), and mapping priority (1 to 1000).',
            'Current Mappings: one editable form per mapping.',
            'Badges: Experimental, and Rule-based mode when no AI model is configured.',
        ],
        'know' => [
            'Viewing needs the View autonomous actions permission. Saving and updating need the Manage autonomous response permission.',
            'Experimental. A mapping only suggests candidate actions; policies decide whether one may run and in which mode.',
            'A mapping does nothing unless Enabled is ticked.',
        ],
        'related' => [
            ['Policies', 'admin.intelligence.autonomous.policies'],
            ['Action catalog', 'admin.intelligence.autonomous.catalog'],
            ['Simulation', 'admin.intelligence.autonomous.simulate'],
            ['Autonomous decisions', 'admin.intelligence.autonomous.decisions'],
        ],
    ],

    'admin.intelligence.autonomous.catalog' => [
        'purpose' => 'A reference list of every action the autonomous engine knows, with its safety class, approval recommendation and how it runs. This feature is marked experimental.',
        'actions' => [
            'This page is read-only. Policies and mappings pick their actions from this list.',
        ],
        'sees' => [
            'Action: display name, internal key and a short description.',
            'Safety: the safety class of the action.',
            'Approval: the approval mode recommended for it.',
            'Targets: the target types it supports.',
            'Execution: the strategy used to carry it out.',
        ],
        'know' => [
            'Needs the View autonomous actions permission.',
            'Experimental. The safety class and recommended approval are guidance for your policies, not a guarantee about what happens on a device.',
            'Use the approval recommendation when you choose a policy mode for an action.',
        ],
        'related' => [
            ['Policies', 'admin.intelligence.autonomous.policies'],
            ['Mappings', 'admin.intelligence.autonomous.mappings'],
            ['Autonomous decisions', 'admin.intelligence.autonomous.decisions'],
        ],
    ],

    'admin.intelligence.autonomous.simulate' => [
        'purpose' => 'Lets you try a decision safely before allowing autonomous actions, and lets you create a decision by hand. This feature is marked experimental.',
        'actions' => [
            'Run Simulation: evaluates the trigger you describe as a dry run and shows a preview. Nothing is saved or executed.',
            'Create Decision (Manual Evaluation form): evaluates a trigger for real and stores the decision, then opens the decisions list.',
            'Fields: trigger source, trigger type, device, finding, incident, severity, risk score and an optional requested mode.',
        ],
        'sees' => [
            'Simulation Preview: recommended action, mode and status, rationale and the full preview as JSON.',
            'Before you run a simulation the preview area only shows a hint.',
            'The form labels and preview headings are written out in plain words (for example Trigger source, Risk score); the rationale lists the matched signals and the recommended action in your language.',
            'Device, finding and incident lists show the 50 most recent entries.',
        ],
        'know' => [
            'Needs the Manage autonomous response permission.',
            'Experimental. Run Simulation is safe. Create Decision is not a simulation: it writes a decision that may then be approved or executed from the Decisions page, depending on the policy.',
            'Simulation results depend on the policies and mappings you have saved, so empty policies give a manual review result.',
        ],
        'related' => [
            ['Autonomous decisions', 'admin.intelligence.autonomous.decisions'],
            ['Policies', 'admin.intelligence.autonomous.policies'],
            ['Mappings', 'admin.intelligence.autonomous.mappings'],
            ['Action catalog', 'admin.intelligence.autonomous.catalog'],
        ],
    ],

    // ---------------------------------------------------------------- Automation

    'admin.automation.index' => [
        'purpose' => 'The home of workflows: automations that run on a schedule, on a DMS event or by hand. Anything that changes protection, power or software waits for a person approval, and every step is recorded.',
        'actions' => [
            'New workflow: opens an empty workflow form (needs the Edit automations permission).',
            'Use this template: starts a new workflow from a ready-made template (needs the Edit automations permission).',
            'Workflow name link: opens the workflow to review, dry run, run or publish it.',
            'Run links under Waiting for an approval and Recent runs: open the run page.',
        ],
        'sees' => [
            'AI line: shows whether an AI model is connected. Without one everything still works with fixed rules.',
            'Waiting for an approval: runs stopped at an approval step.',
            'Workflows: name, trigger and version, tags such as drafted by AI or pre-approved, and a status (published green, draft amber, archived gray).',
            'Templates: ready-made starting points with a short summary.',
            'Recent runs: workflow name, a dry run tag, and status.',
        ],
        'know' => [
            'Needs the View automations permission. Creating and editing needs the Edit automations permission, running needs the Run automations permission, publishing needs the Publish automations permission.',
            'New workflows are saved as drafts and cannot run for real until a person publishes them.',
            'There is no API route and no AI path that publishes, runs or approves a workflow.',
        ],
        'related' => [
            ['Runs', 'admin.automation.runs'],
            ['AI helpers', 'admin.automation.ai'],
            ['Legacy tools', 'admin.automation.legacy'],
            ['New workflow', 'admin.automation.workflows.create'],
        ],
    ],

    'admin.automation.workflows.create' => [
        'purpose' => 'Creates a new workflow: a trigger, optional conditions and a list of steps written as JSON. It is saved as a draft.',
        'actions' => [
            'Definition (JSON): the text box holding the workflow. A template fills it in when you came from Use this template.',
            'Save as draft: validates and saves the workflow, which then cannot run for real until published.',
            'Cancel: returns to the Automation page.',
            'Start from an example: pick a ready workflow to fill the text box. It replaces what is in the box, and you can edit it afterwards.',
            'Available actions: the list of step actions you can use, shown next to the editor.',
        ],
        'sees' => [
            'In Modern view: the maintenance schedule form previews the window on a 24-hour track with a calendar and the first windows; the workflow pages draw the flow of the definition as cards you can move or remove.',
            'Available actions list: each action key, its risk (read or change) and a description.',
            'Value placeholders: steps.STEP_ID.FIELD, trigger.data.device_id and run.id can be used inside values.',
            'Error box: if the definition is not accepted, the reasons are shown above the form.',
        ],
        'know' => [
            'Needs the Edit automations permission.',
            'Actions marked change need an approval.require step before them.',
            'Saving only creates a draft. Test it with a dry run, then have someone with the Publish automations permission publish it.',
        ],
        'related' => [
            ['Automation', 'admin.automation.index'],
            ['AI helpers', 'admin.automation.ai'],
        ],
    ],

    'admin.automation.workflows.show' => [
        'purpose' => 'Shows one workflow, its status and safety checks, and lets you dry run, run, publish, archive or edit it.',
        'actions' => [
            'Dry run: runs the workflow in simulation, optionally against a sample device. Steps that would change something are only simulated (needs the Edit automations permission).',
            'Run now: starts a real run, only for published workflows (needs the Run automations permission). You may pick one device or use the targets in the workflow.',
            'Publish: makes a draft or archived workflow live (needs the Publish automations permission).',
            'Archive: retires the workflow (needs the Publish automations permission).',
            'The pre-approval switch on a workflow: lets changing steps run without an approval step. Needs the Publish automations permission and the Administer the platform permission, and is not offered for AI drafts.',
            'Save as new draft version: saves your JSON edits as a new version.',
        ],
        'sees' => [
            'In Modern view: the maintenance schedule form previews the window on a 24-hour track with a calendar and the first windows; the workflow pages draw the flow of the definition as cards you can move or remove.',
            'Status and version, plus a note when it was drafted by AI or is pre-approved.',
            'Safety problems: a list of issues found in the definition that should be fixed before publishing.',
            'Definition (JSON): editable with the Edit automations permission, otherwise shown read-only.',
            'Runs: the runs of this workflow with date, a dry run tag and status.',
            'Devices: which devices a run uses without a chosen device, and a warning when more devices match than the workflow limit allows.',
        ],
        'know' => [
            'Needs the View automations permission to open the page.',
            'A run with more devices than the limit of the workflow does not start at all: it is not cut to the first devices. Raise the limit on purpose or narrow the targets.',
            'Saving an edit creates a new draft version and removes any pre-approval, so it must be published again.',
            'An AI drafted workflow must be reviewed step by step by a person before publishing.',
            'Pre-approval removes the approval pause for changing steps. Use it only for workflows you fully trust.',
        ],
        'related' => [
            ['Automation', 'admin.automation.index'],
            ['Runs', 'admin.automation.runs'],
            ['AI helpers', 'admin.automation.ai'],
        ],
    ],

    'admin.automation.runs' => [
        'purpose' => 'Lists every run of every workflow, newest first.',
        'actions' => [
            'Workflow name link: opens that run to see its steps.',
            'Back to workflows: returns to the Automation page.',
        ],
        'sees' => [
            'In Modern view: a topology map of your network (hub, switches, subnets), a radar of unknown devices, a rack of switches with port lights, a switchboard of remote sessions, an ID badge for your profile, a keychain for your security keys, and a vault for endpoint backups.',
            'Each row: workflow name, start time, how it was triggered, number of devices, and a dry run tag when it was a simulation.',
            'Status on the right: for example running, awaiting approval, succeeded, failed or canceled.',
        ],
        'know' => [
            'Needs the View automations permission. Read-only.',
            'Dry runs are marked and never change anything.',
        ],
        'related' => [
            ['Automation', 'admin.automation.index'],
            ['Legacy tools', 'admin.automation.legacy'],
        ],
    ],

    'admin.automation.runs.show' => [
        'purpose' => 'Shows every step of one workflow run and what became of it, and is where a waiting approval is decided.',
        'actions' => [
            'Approve and Reject (with an optional note): decide the approval step of a run that is awaiting approval (needs the Run automations permission).',
            'Cancel this run: stops a run that has not finished (needs the Run automations permission).',
            'All runs: returns to the runs list.',
        ],
        'sees' => [
            'Banners: a dry run notice, and any run error.',
            'Approval needed box: the reason, when it expires and how many devices are in the run.',
            'Steps: step ID, action, a simulated tag for dry runs, status (with attempt number when retried) and a message.',
        ],
        'know' => [
            'Needs the View automations permission to open the page.',
            'Approving it asks for your password; the person who started the run may approve it.',
            'Dry runs never change anything: simulated steps are only shown as what would happen.',
        ],
        'related' => [
            ['Runs', 'admin.automation.runs'],
            ['Automation', 'admin.automation.index'],
        ],
    ],

    'admin.automation.ai' => [
        'purpose' => 'Optional AI helpers that summarize, explain and draft. They only propose; they cannot run, approve or publish anything, and they never see passwords or keys.',
        'actions' => [
            'Summarize: writes a summary of a chosen device.',
            'Explain (patch run): explains a chosen patch run.',
            'Explain (workflow run): explains a chosen automation run.',
            'Draft reply: drafts a reply for a chosen help desk ticket. It is saved as an internal draft comment only a person can publish.',
            'Create a draft (Suggest a workflow): turns a goal you type into a draft workflow to review and publish yourself (needs the Edit automations permission).',
            'AI model settings: opens the integrations page where the model is connected.',
        ],
        'sees' => [
            'Status line: whether an AI model is connected. Without one the helpers answer from fixed rules and templates.',
            'License note: when a model is connected, a green, amber, red or unknown level with guidance about its license.',
            'Result box: the answer, marked AI proposal (not applied) or Rule-based answer, with the model name.',
        ],
        'know' => [
            'Needs the Use AI helpers permission. Each helper call is limited to 20 per minute.',
            'With a model connected, prompts contain only your organization data, trimmed and scrubbed of secrets, and every call is audited.',
            'DMS ships no model weights. You download the model and accept its license; the license note is guidance, not legal advice.',
            'AI answers can be wrong. Check them before acting.',
        ],
        'related' => [
            ['Automation', 'admin.automation.index'],
            ['Runs', 'admin.automation.runs'],
        ],
    ],

    'admin.automation.legacy' => [
        'purpose' => 'Links to the earlier endpoint intelligence, AI, autonomy and remediation pages, which are kept working but get no new features.',
        'actions' => [
            'Each link opens the matching page. Only links you have permission for are shown.',
            'Back to Automation: returns to the workflows page.',
        ],
        'sees' => [
            'Endpoint intelligence (current): Fleet health, Risk dashboard, Incidents and Assistant.',
            'Legacy list: Remediation, Action history, Approvals, Autonomy, Autonomous decisions, policies, mappings, catalog and simulation.',
            'Tags: legacy, and legacy plus experimental for the autonomy pages.',
        ],
        'know' => [
            'Needs the View automations permission. Each link also needs its own permission.',
            'The legacy pages keep their data and routes, but overlap with workflows. Prefer a workflow for anything new, because workflows have approvals, a dry run and a full audit trail.',
            'Workflow approvals are decided on the run page, not on the legacy Approvals page.',
        ],
        'related' => [
            ['Automation', 'admin.automation.index'],
            ['Fleet health', 'admin.intelligence.health'],
            ['Remediation', 'admin.intelligence.remediation'],
            ['Autonomous decisions', 'admin.intelligence.autonomous.decisions'],
        ],
    ],
];
