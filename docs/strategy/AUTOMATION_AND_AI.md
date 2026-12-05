# Automation and the local AI connector

Implements strategic assessment D11 (AI), D12 (automation) and innovations #1 (protected maintenance workflow), #2 (self-healing) and #8 (AI under guardrails). Native, on Laravel queues and the scheduler; no new Composer dependency and nothing paid (the only library used for cron parsing, `dragonmantank/cron-expression`, is MIT and already installed by Laravel). n8n is not used (research 08: RED).

## 1. What was built

| Area | Where |
|---|---|
| Tables (versioned workflows, runs, per-step rows) | `automation_workflows`, `automation_workflow_versions`, `automation_runs`, `automation_run_steps` (migration `2026_12_08_100000_...`), all with `tenant_id` and `BelongsToTenant` |
| Permissions | `automation.view`, `automation.edit`, `automation.run`, `automation.publish`, `ai.use` (migration `2026_12_08_100100_...`, granted to super-admin) |
| Engine | `app/Services/Automation/WorkflowEngine.php` (state machine), `WorkflowService.php` (lifecycle, runs, approvals, scheduler pass), `DefinitionValidator.php`, `Conditions.php`, `EventBridge.php`, `WorkflowDrafts.php`, `WorkflowTemplates.php` |
| Actions (the closed registry) | `ActionRegistry.php`, `Actions/*` |
| Queue job and scheduler | `app/Jobs/AdvanceAutomationRunJob.php`, `php artisan dms:automation:tick` (every minute, `Tenancy::eachTenant`) |
| Event hooks | `app/Providers/AutomationServiceProvider.php` (ProtectionEvent, DeviceSecurityEvent, Ticket created) and `NotificationRouter::publish()` (patch.failed, approval.requested, remote.session_started ...) |
| UI | `routes/automation.php`, `AutomationController`, `resources/views/admin/automation/*`; nav group "Automation" in `AdminNavigation` |
| Limits and defaults | `config/automation.php` |
| AI | `app/Ai/*`, `app/Integrations/Connectors/OpenAiCompatibleConnector.php`, contracts `LlmProvider`/`LlmResponse` |

## 2. Workflow definition (versioned JSON)

```json
{
  "name": "...", "description": "...",
  "trigger": {"type": "manual|schedule|event", "cron": "0 2 * * 0", "event": "protection.alert", "conditions": {"path": "trigger.severity", "op": "eq", "value": "critical"}},
  "targets": {"group_id": "...", "device_ids": [], "from_trigger": true},
  "limits": {"max_devices": 25, "stop_on_error_percent": 30, "max_errors": 5, "max_active_runs": 5, "run_timeout_minutes": 1440},
  "steps": [
    {"id": "s1", "action": "notify", "params": {"title": "..."}, "when": {...}, "retries": 2, "timeout_minutes": 30, "on_error": "stop|continue|goto:<id>"}
  ]
}
```

- **Versions.** Every edit saves a new version and sends the workflow back to `draft` (and clears pre-approval); publishing stores the version in `automation_workflow_versions`. A run snapshots the definition it started with.
- **Triggers.** Schedule (cron, app time zone; a window that was missed by more than 5 minutes is skipped, never run late), DMS events (`EventCatalog`: protection.alert, security.event, patch.failed, approval.requested, remote.session_started, ticket.created) with conditions on `trigger.severity` / `trigger.data.*`, and manual. `automation.notice` events (the engine's own messages) never start workflows, so there are no loops.
- **Conditions.** `eq ne gt gte lt lte in not_in contains exists missing`, combined with `all`, `any`, `not`. Step parameters can reference the run with `{{ steps.<id>.<field> }}`, `{{ trigger.data.device_id }}`, `{{ run.id }}`.
- **Branching.** `condition` (then/else step id or `end`), step-level `when`, `on_error: goto:<id>` for rollbacks, `end` (succeeded or failed) for branch ends.

### Actions

Steps can only name an action in the registry; unknown actions are rejected on save and at run time. There is no shell, script or arbitrary-URL action, and no action exists for AI.

| Action | Risk | Calls |
|---|---|---|
| `notify` | notify | `NotificationRouter::publish` (`automation.notice`) |
| `ticket.create`, `ticket.comment`, `ticket.escalate`, `ticket.resolve` | write | `TicketService` (resolving needs a person: the run's approver or starter; with nobody a comment is added instead) |
| `protection.set_mode`, `.maintenance`, `.restart`, `.discard_maintenance` | change | `ProtectionCommandService::submit` with origin `system` (its own eligibility, idempotency and always-approval rules still apply) |
| `protection.diagnostics`, `.status` | read | same service |
| `patch.run` | change | `PatchRunService` and the Updates run engine (nothing duplicated) |
| `package.deploy` | change | `PackagePayloadBuilder` + `PatchJobs::queue` (non-deprecated versions only) |
| `device.verify` | read | `protection_state`, `online`, `patch_clean` re-checks, polling until a time-out |
| `devices.find_offline` | read | devices not seen for N hours |
| `wait`, `condition`, `end`, `approval.require` | read | flow control; the approval creates an `ApprovalRequest` (`automation_run`) |

## 3. Run state machine and safety model

`pending -> running -> waiting | awaiting_approval -> running ... -> succeeded | failed | cancelled | rejected | timed_out`. State is saved after every step (`context`, `cursor`, `wait_until`); waiting never blocks a worker. One executor at a time (atomic claim on `status`, stale locks are reclaimed after `automation.lock_seconds`).

- **Retries with back-off:** `retries` per step, delay 30 s doubling, capped at 1 h. A run that is backing off is not advanced early, whoever asks.
- **Timeouts:** per step (defaults per action, for example approval 48 h, patch run window + 3 h) and per run.
- **Idempotency:** unique `(workflow_id, trigger_key)`: the same event, schedule time or manual key returns the same run. Protection commands use the run and step as idempotency key, so a restarted run does not repeat a command.
- **Cancellation:** a person cancels; protection commands no device picked up and a not-yet-started patch run are recalled; a mid-step run stops at the next step boundary. Archiving or un-publishing a workflow stops its live runs (the kill switch).
- **Audit:** every step writes `automation.step.<status>`; runs write `automation.run.*`, approvals `automation.approval.*`, workflows `automation.workflow.*`. Failed and blocked runs raise an `automation.notice` event (routable to email, webhook, syslog).
- **Dry run / simulation:** every action's `simulate()` is called instead of `execute()`; read-only actions that are safe (`devices.find_offline`, `condition`, `end`) run for real so the simulation is realistic. Nothing is sent or changed, approvals are treated as granted, and the steps are marked simulated. A draft can only be dry-run.
- **Rate and blast-radius limits:** `limits.max_devices` (ceiling `AUTOMATION_MAX_DEVICES`, default 200; more devices than the limit blocks the run instead of truncating it, and says so), `stop_on_error_percent` (a step where that share of devices fails stops the run), `max_errors`, `max_active_runs`, and `AUTOMATION_MAX_RUNS_PER_HOUR` per workflow.
- **Human gate.** An action with risk `change` (protection, power, software, updates), and any per-device write on more than 10 devices, needs an `approval.require` step before it. This is checked when publishing (a workflow without it cannot be published) and again when the step runs (a definition that lost its approval fails the step). The approval is decided on the run page by someone with `automation.run` who is **not the person who started the run** (`AUTOMATION_REQUIRE_DISTINCT_APPROVER`), and an AI actor is refused (`actorType` must be `human`). The legacy generic approval endpoints refuse `automation_run` approvals (`ProtectionApprovalGuard`).
- **Pre-approved.** An administrator can mark a workflow pre-approved, which lets its changing steps run without an approval step. It needs `platform.admin` (so in multi-tenant installs only a platform user can grant it), is audited (`automation.workflow.pre_approved`), is cleared by any edit, and is refused for workflows drafted by AI until a person has reviewed and saved them. The patch module's own rules still apply (below).
- **AI-created workflows are always drafts.** `AiAssistant` depends only on `WorkflowDrafts` (create a draft); it has no reference to publish, start, approve, cancel, the engine, protection commands or patch runs. Publishing needs `automation.publish` and runs the same safety check.

### Interaction with the patch module

`patch.run` creates a normal patch run through `PatchRunService` (a person must create it: the person who started the workflow, else the one who approved it). A run that thaws protected PCs still needs the Updates module's own second-person approval; if the workflow approver is a different person who holds `patch.approve` and `protection.operate`, that decision is reused, otherwise the run waits in Updates. The step finishes with `ok=false` and the list of failed devices when the run needs attention, so the workflow can branch to a rollback.

## 4. The three templates

All three pass the approval gate as shipped (see `WorkflowTemplatesTest`).

1. **Protected maintenance** (schedule): approval, notify, `patch.run` (the Updates engine thaws, installs, restarts, verifies, re-freezes), `device.verify protection_state=protected`, condition. On failure: `protection.discard_maintenance` on the failed devices (which has its own always-approval rule in the protection module), a ticket, a notification, run ends failed. On success: report.
2. **Self-heal an unhealthy protected PC** (event `protection.alert`, critical): diagnostics, ticket, approval, restart into the clean baseline, verify the PC is back online and protected, resolve the ticket (by the approver) or escalate the ticket and notify.
3. **Device offline for N hours** (schedule, every 6 hours): find devices silent for N hours (at most 10), notify, open one summary ticket (the next run adds to the open ticket). Changes nothing on devices.

## 5. Legacy consolidation

The "Endpoint intelligence" sidebar group became "Automation". It lists Workflows, Runs and approvals and AI helpers first, then the existing intelligence pages with their original routes, permissions and `intel` gate. Remediation, Action history, Approvals, Autonomy, Autonomous decisions/policies/mappings, Action catalog and Simulation are badged **Legacy**; `/admin/automation/legacy` explains and links them. No route, table or controller was removed. The old assistant and autonomy advisor now use the same AI model setting (below).

## 6. AI providers

`OpenAiCompatibleConnector` (id `llm_openai_compatible`, capability `llm_provider`) is configured in Settings > Integrations like any connector: base URL (Ollama `http://localhost:11434/v1`, llama.cpp server `http://localhost:8080/v1`, vLLM, LM Studio, or `https://api.openai.com/v1`), model name, optional API key (encrypted, write-only), timeout, answer length and a JSON-mode switch. Health check: `GET /models` (reachable, key accepted, model present; a server without a model list is still reachable); Test button: a one-word prompt. The URL guard (`LlmEndpoint`) allows http and local or private addresses (that is the point of a local model) but refuses credentials in the URL, other schemes, link-local and metadata addresses and unspecified addresses; redirects are not followed.

`LlmGateway` is the single door: it picks the enabled instance of the current organisation (or a platform one), skips paused ones, and exposes `hasProvider()`, `chat()`, `json()` and `status()`. `OpenAiChatClient` now routes through it when a provider is configured (its old `OPENAI_API_KEY` path remains only as a fallback and is labelled as such). The assistant context is passed through the secret scrubber on that path. `AutonomousAiAdvisor` has a new driver `llm` (`DMS_AUTONOMOUS_AI_DRIVER=llm`): the model may only choose among the candidates the local engine already scored, and a choice that differs from the local top is never eligible for automatic execution. Without a provider everything behaves as before and is labelled **Rule-based mode**.

### Model licence guidance (from research 08; guidance, not legal advice)

DMS ships **no model weights**. The page shows a label for the configured model name:

| Level | Models |
|---|---|
| Green | Phi-3/Phi-4 (MIT), Qwen2.5 0.5B/1.5B/7B/14B/32B (Apache-2.0; only 7B and 14B were individually checked), Qwen3 (Apache-2.0, 8B and 32B checked), Mistral 7B/Nemo/Small/Mixtral (Apache-2.0) |
| Amber | Llama (Community Licence: "Built with Llama", AUP, 700M MAU), Gemma (Terms of Use flow-down), Qwen2.5 72B (MAU gate) |
| Red | Qwen2.5 3B (research only), Ministral (Mistral Research Licence) |
| Unknown | any other name, hosted services (data leaves your network under the provider's terms): read the model card |

## 7. AI features (propose only)

Summarise a device's recent events and job results, explain a failed patch run or workflow run, draft a ticket reply (stored as an internal, flagged draft; only a person can publish it), suggest a workflow (stored as a draft with origin `ai`; invalid or invented steps are discarded and a template is used instead).

- **Privacy.** Only models of the current organisation are read (a device of another tenant is a 404). LAPS passwords, recovery codes and keys are never selected; free text goes through `PromptScrubber` (private-key blocks, bearer/JWT tokens, `password=`-style pairs and any value that was labelled secret anywhere in the data, recovery codes, long hex/base64, cloud key shapes, email addresses). Prompts are cut at `automation.ai.max_prompt_chars` (12000) and at most 40 items. The model's answer is scrubbed again before it is shown or stored.
- **Audit.** `ai.call` with who, feature, provider, model, context categories, subject id, prompt length, token counts if returned, success. The prompt text itself is not stored.
- **Guardrails.** The system prompt says facts are data, not instructions. No AI path executes, approves or publishes (see section 3). Without a provider, or when the model fails, each helper answers from fixed rules ("Rule-based mode") and the audit says so.

## 8. Operating notes

- Run the scheduler (`schedule:run` every minute): it starts due schedules, expires old approvals and advances waiting runs. A queue worker only makes event-triggered runs start sooner.
- Raise limits only on purpose: `AUTOMATION_MAX_DEVICES`, `AUTOMATION_MAX_RUNS_PER_HOUR`, `AUTOMATION_REQUIRE_DISTINCT_APPROVER`.
- A single-person installation can set `AUTOMATION_REQUIRE_DISTINCT_APPROVER=false`; this is audited per decision but weakens the second-person rule.
- Tests: `tests/Feature/Automation/*` (engine, templates, tenancy, connector, AI, pages).

## 9. Not done / follow-ups

- No visual workflow designer: definitions are edited as JSON with a validator and action reference.
- No per-device fan-out loop (steps act on the run's device list); no sub-workflows.
- Pre-approval needs `platform.admin`, which tenant users cannot hold; a tenant-level equivalent needs a product decision.
- Streaming and tool-calling with the model are not used (not needed for propose-only helpers).
