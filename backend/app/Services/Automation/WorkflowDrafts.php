<?php

namespace App\Services\Automation;

use App\Models\Automation\AutomationWorkflow;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Str;

/**
 * Creating draft workflows, and nothing else. Deliberately small: the AI helpers depend on THIS class, not on WorkflowService, so
 * they have no code path to publish, start, approve or cancel anything. A draft is inert until a person publishes it.
 */
class WorkflowDrafts
{
    public function __construct(private readonly DefinitionValidator $validator, private readonly AuditLogger $audit)
    {
    }

    /** @param array<string,mixed> $definition */
    public function createDraft(array $definition, ?User $actor, string $origin = 'human', ?string $templateKey = null): AutomationWorkflow
    {
        $definition = $this->normalise($definition);
        $this->assertValid($definition);
        $workflow = AutomationWorkflow::query()->create([
            'id' => (string) Str::orderedUuid(),
            'name' => mb_substr((string) $definition['name'], 0, 160),
            'description' => isset($definition['description']) ? mb_substr((string) $definition['description'], 0, 1000) : null,
            'status' => 'draft', 'version' => 1, 'definition' => $definition,
            'trigger_type' => (string) $definition['trigger']['type'],
            'trigger_event' => ($definition['trigger']['type'] ?? '') === 'event' ? (string) $definition['trigger']['event'] : null,
            'origin' => in_array($origin, ['human', 'template', 'ai'], true) ? $origin : 'human',
            'template_key' => $templateKey, 'created_by' => $actor?->id,
            'pre_approved' => false,
        ]);
        $this->audit->log('automation.workflow.created', 'automation_workflow', $workflow->id, null, ['name' => $workflow->name, 'origin' => $workflow->origin, 'template' => $templateKey], $actor?->id);

        return $workflow;
    }

    /** @param array<string,mixed> $definition @return array<string,mixed> */
    public function normalise(array $definition): array
    {
        $definition['name'] = trim((string) ($definition['name'] ?? ''));
        if ($definition['name'] === '') {
            throw new AutomationException('invalid_definition', 'The workflow needs a name.', ['The workflow needs a name.']);
        }
        $definition['trigger'] = (array) ($definition['trigger'] ?? ['type' => 'manual']);
        $definition['steps'] = array_values((array) ($definition['steps'] ?? []));

        return $definition;
    }

    /** @param array<string,mixed> $definition */
    public function assertValid(array $definition): void
    {
        $problems = $this->validator->validate($definition);
        if ($problems !== []) {
            throw new AutomationException('invalid_definition', 'The workflow definition has problems.', $problems);
        }
    }
}
