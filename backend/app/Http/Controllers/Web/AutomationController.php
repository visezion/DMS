<?php

namespace App\Http\Controllers\Web;

use App\Ai\AiAssistant;
use App\Ai\LlmGateway;
use App\Http\Controllers\Controller;
use App\Models\ApprovalRequest;
use App\Models\Automation\AutomationRun;
use App\Models\Automation\AutomationWorkflow;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Helpdesk\Ticket;
use App\Models\Patch\PatchRun;
use App\Models\User;
use App\Services\Automation\ActionRegistry;
use App\Services\Automation\AutomationException;
use App\Services\Automation\DefinitionValidator;
use App\Services\Automation\WorkflowService;
use App\Services\Automation\WorkflowTemplates;
use App\Services\Security\ActionConfirmation;
use App\Support\JsonErrorLocator;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The Automation area: workflows, runs, approvals, the AI helpers and the links to the legacy intelligence/remediation pages. */
class AutomationController extends Controller
{
    public function __construct(private readonly WorkflowService $workflows)
    {
    }

    public function index(Request $request): View
    {
        return view('admin.automation.index', [
            'workflows' => AutomationWorkflow::query()->where('status', '!=', 'archived')->orderBy('name')->get(),
            'runs' => AutomationRun::query()->latest()->limit(10)->get(),
            'waiting' => AutomationRun::query()->where('status', 'awaiting_approval')->latest()->get(),
            'templates' => WorkflowTemplates::catalog(),
            'ai' => app(LlmGateway::class)->status(),
            'can' => $this->can($request),
        ]);
    }

    public function runs(): View
    {
        return view('admin.automation.runs', ['runs' => AutomationRun::query()->with('workflow:id,name')->latest()->limit(100)->get()]);
    }

    public function create(Request $request): View
    {
        $key = (string) $request->query('template', '');
        $definition = isset(WorkflowTemplates::catalog()[$key])
            ? WorkflowTemplates::definition($key, ['hours' => (int) $request->query('hours', 24)])
            : ['name' => 'New workflow', 'trigger' => ['type' => 'manual'], 'targets' => [], 'limits' => ['max_devices' => 10], 'steps' => [['id' => 'tell', 'action' => 'notify', 'params' => ['title' => 'Hello', 'message' => 'A workflow ran.']]]];

        return view('admin.automation.workflow-form', [
            'workflow' => null, 'json' => json_encode($definition, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'template' => isset(WorkflowTemplates::catalog()[$key]) ? $key : null,
            'actions' => app(ActionRegistry::class)->all(), 'groups' => DeviceGroup::query()->orderBy('name')->get(['id', 'name']),
            'examples' => collect(WorkflowTemplates::examples())->map(fn (array $e): array => [
                'key' => $e['key'], 'label' => $e['label'], 'summary' => $e['summary'], 'template' => $e['template'],
                'json' => json_encode($e['definition'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ])->values()->all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(['definition' => ['required', 'string', 'max:100000'], 'template' => ['nullable', 'string', 'max:64']]);
        try {
            $workflow = $this->workflows->createDraft($this->decode($request), $this->user($request), $request->filled('template') ? 'template' : 'human', $request->input('template') ?: null);
        } catch (AutomationException $e) {
            return back()->withInput()->withErrors(['definition' => array_merge([$e->getMessage()], $e->problems)]);
        }

        return redirect()->route('admin.automation.workflows.show', $workflow->id)->with('status', 'Draft saved. Try it with a dry run, then publish it when you are happy.');
    }

    public function show(string $id, Request $request): View
    {
        $workflow = AutomationWorkflow::query()->findOrFail($id);
        $validator = app(DefinitionValidator::class);

        return view('admin.automation.workflow-show', [
            'workflow' => $workflow,
            'runs' => AutomationRun::query()->where('workflow_id', $workflow->id)->latest()->limit(15)->get(),
            'safety' => $validator->safetyProblems((array) $workflow->definition, (bool) $workflow->pre_approved),
            'json' => json_encode($workflow->definition, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'actions' => app(ActionRegistry::class)->all(),
            'targetPreview' => $this->targetPreview($workflow),
            'devices' => Device::query()->orderBy('hostname')->limit(300)->get(['id', 'hostname']),
            'can' => $this->can($request),
        ]);
    }

    /** @return array{names:list<string>,matched:int,max:int,too_many:bool} */
    private function targetPreview(AutomationWorkflow $workflow): array
    {
        $p = $this->workflows->previewTargets($workflow);
        $names = $p['ids'] === [] ? [] : Device::query()->whereIn('id', array_slice($p['ids'], 0, 10))->orderBy('hostname')->pluck('hostname')->map(fn ($h) => (string) $h)->all();

        return ['names' => $names, 'matched' => $p['matched'], 'max' => $p['max'], 'too_many' => $p['too_many']];
    }

    public function update(string $id, Request $request): RedirectResponse
    {
        $request->validate(['definition' => ['required', 'string', 'max:100000']]);
        $workflow = AutomationWorkflow::query()->findOrFail($id);
        try {
            $this->workflows->update($workflow, $this->decode($request), $this->user($request));
        } catch (AutomationException $e) {
            return back()->withInput()->withErrors(['definition' => array_merge([$e->getMessage()], $e->problems)]);
        }

        return back()->with('status', 'Saved as a draft (version '.$workflow->version.'). It must be published again before it runs.');
    }

    public function publish(string $id, Request $request): RedirectResponse
    {
        $workflow = AutomationWorkflow::query()->findOrFail($id);

        return $this->attempt(fn () => $this->workflows->publish($workflow, $this->user($request)), 'Published. Scheduled and event triggers are now live.');
    }

    public function archive(string $id, Request $request): RedirectResponse
    {
        $workflow = AutomationWorkflow::query()->findOrFail($id);
        $this->workflows->archive($workflow, $this->user($request));

        return redirect()->route('admin.automation.index')->with('status', 'Archived. Its runs in progress were stopped.');
    }

    public function preApprove(string $id, Request $request): RedirectResponse
    {
        $workflow = AutomationWorkflow::query()->findOrFail($id);
        $on = $request->boolean('on');
        if ($on) {
            $request->validate(ActionConfirmation::rule());
            app(ActionConfirmation::class)->require($this->user($request), $request->input('confirm_password'), 'automation.workflow.pre_approve', 'automation_workflow', (string) $workflow->id);
        }

        return $this->attempt(fn () => $this->workflows->setPreApproved($workflow, $on, $this->user($request)), $on ? 'Marked pre-approved. Its changing steps no longer need an approval step.' : 'Pre-approval removed.');
    }

    public function dryRun(string $id, Request $request): RedirectResponse
    {
        $workflow = AutomationWorkflow::query()->findOrFail($id);
        $request->validate(['device_id' => ['nullable', 'string', 'max:64']]);
        $data = $request->filled('device_id') ? ['device_id' => (string) $request->input('device_id')] : [];
        try {
            $run = $this->workflows->start($workflow, 'manual', null, $data, $this->user($request), true);
            $this->workflows->advanceNow($run);
        } catch (AutomationException $e) {
            return back()->withErrors(['run' => $e->getMessage()]);
        }

        return redirect()->route('admin.automation.runs.show', $run->id)->with('status', 'Dry run finished. Nothing was changed or sent.');
    }

    public function run(string $id, Request $request): RedirectResponse
    {
        $workflow = AutomationWorkflow::query()->findOrFail($id);
        $request->validate(['device_id' => ['nullable', 'string', 'max:64']]);
        $data = $request->filled('device_id') ? ['device_id' => (string) $request->input('device_id')] : [];
        try {
            $run = $this->workflows->start($workflow, 'manual', null, $data, $this->user($request), false);
            $this->workflows->dispatch($run);
        } catch (AutomationException $e) {
            return back()->withErrors(['run' => $e->getMessage()]);
        }

        return redirect()->route('admin.automation.runs.show', $run->id)->with('status', 'Run started.');
    }

    public function showRun(string $id, Request $request): View
    {
        $run = AutomationRun::query()->with('workflow:id,name')->findOrFail($id);

        return view('admin.automation.run-show', [
            'run' => $run, 'steps' => $run->steps()->get(),
            'approval' => $run->approval_request_id ? ApprovalRequest::query()->find($run->approval_request_id) : null,
            'can' => $this->can($request),
        ]);
    }

    public function cancelRun(string $id, Request $request): RedirectResponse
    {
        $run = AutomationRun::query()->findOrFail($id);

        return $this->attempt(fn () => $this->workflows->cancel($run, $this->user($request)), 'Run cancelled.');
    }

    public function decide(string $id, string $decision, Request $request): RedirectResponse
    {
        $run = AutomationRun::query()->findOrFail($id);
        abort_unless(in_array($decision, ['approve', 'reject'], true), 404);
        $note = $request->filled('note') ? (string) $request->input('note') : null;
        if ($decision === 'approve') {
            $request->validate(ActionConfirmation::rule());
            app(ActionConfirmation::class)->require($this->user($request), $request->input('confirm_password'), 'automation.run.approve', 'automation_run', (string) $run->id);
        }

        return $this->attempt(fn () => $this->workflows->decide($run, $this->user($request), $decision === 'approve', $note), $decision === 'approve' ? 'Approved. The run continues.' : 'Rejected. The run stopped.');
    }

    // ---- AI ----------------------------------------------------------------------------------------------------------

    public function ai(Request $request): View
    {
        return view('admin.automation.ai', [
            'ai' => app(LlmGateway::class)->status(),
            'devices' => Device::query()->orderBy('hostname')->limit(300)->get(['id', 'hostname']),
            'patchRuns' => PatchRun::query()->latest()->limit(20)->get(['id', 'name', 'status']),
            'autoRuns' => AutomationRun::query()->latest()->limit(20)->get(['id', 'status', 'definition']),
            'tickets' => Ticket::query()->latest()->limit(30)->get(['id', 'number', 'subject']),
            'result' => session('ai_result'),
            'can' => $this->can($request),
        ]);
    }

    public function aiRun(string $feature, Request $request, AiAssistant $assistant): RedirectResponse
    {
        $user = $this->user($request);
        try {
            $result = match ($feature) {
                'summarise-device' => $assistant->summariseDevice(Device::query()->findOrFail((string) $request->validate(['device_id' => 'required|string|max:64'], ['device_id.required' => 'Choose a device first.'])['device_id']), $user),
                'explain-patch-run' => $assistant->explainPatchRun(PatchRun::query()->findOrFail((string) $request->validate(['patch_run_id' => 'required|string|max:64'], ['patch_run_id.required' => 'Choose a patch run first.'])['patch_run_id']), $user),
                'explain-run' => $assistant->explainAutomationRun(AutomationRun::query()->findOrFail((string) $request->validate(['run_id' => 'required|string|max:64'], ['run_id.required' => 'Choose a workflow run first.'])['run_id']), $user),
                'ticket-reply' => $assistant->draftTicketReply(Ticket::query()->findOrFail((string) $request->validate(['ticket_id' => 'required|string|max:64'], ['ticket_id.required' => 'Choose a ticket first.'])['ticket_id']), $user),
                'suggest-workflow' => $this->suggest($request, $assistant, $user),
                default => abort(404),
            };
        } catch (AutomationException $e) {
            return back()->withErrors(['ai' => $e->getMessage()]);
        }

        return back()->with('ai_result', ['feature' => $feature] + $result);
    }

    private function suggest(Request $request, AiAssistant $assistant, User $user): array
    {
        abort_unless($user->hasPermission('automation.edit'), 403);

        return $assistant->suggestWorkflow((string) $request->validate(['goal' => 'required|string|max:600'], ['goal.required' => 'Describe what the workflow should do.'])['goal'], $user);
    }

    // ---- legacy ------------------------------------------------------------------------------------------------------

    public function legacy(): View
    {
        return view('admin.automation.legacy');
    }

    // ---- helpers -----------------------------------------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function decode(Request $request): array
    {
        $decoded = json_decode((string) $request->input('definition'), true);
        if (! is_array($decoded)) {
            $at = JsonErrorLocator::locate((string) $request->input('definition'));
            throw new AutomationException('invalid_json', 'The definition is not valid JSON.', [$at === null
                ? 'The definition must be a JSON object, written between { and }.'
                : 'Check the text near line '.$at['line'].', column '.$at['column'].'.']);
        }

        return $decoded;
    }

    private function attempt(\Closure $do, string $success): RedirectResponse
    {
        try {
            $do();
        } catch (AutomationException $e) {
            return back()->withErrors(['automation' => array_merge([$e->getMessage()], $e->problems)]);
        }

        return back()->with('status', $success);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** @return array<string,bool> */
    private function can(Request $request): array
    {
        $user = $request->user();
        $has = fn (string $p): bool => $user instanceof User && $user->hasPermission($p);

        return ['edit' => $has('automation.edit'), 'run' => $has('automation.run'), 'publish' => $has('automation.publish'), 'ai' => $has('ai.use'), 'platform' => $has('platform.admin')];
    }
}
