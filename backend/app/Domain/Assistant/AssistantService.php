<?php

namespace App\Domain\Assistant;

use App\Domain\Common\DeviceProtectionFactsBuilder;
use App\Domain\Remediation\ActionCatalog;
use App\Domain\Remediation\ProtectionActionExecutor;
use App\Domain\Remediation\ProtectionAiActions;
use App\Models\AiInvestigation;
use App\Models\AiRecommendation;
use App\Models\AssistantMessage;
use App\Models\AssistantSession;
use App\Models\CorrelatedIncident;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DeviceHealthScore;
use App\Models\DeviceHealthSnapshot;
use App\Models\DeviceRiskScore;
use App\Models\OperatorConversation;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Models\ThreatFinding;
use App\Models\User;
use App\Services\Protection\ProtectionStatus;
use App\Services\Protection\Queries\ProtectionDeviceQuery;
use App\Services\Protection\Queries\ProtectionOverviewQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Illuminate\Support\Str;

class AssistantService
{
    /** The suggested questions on the assistant page (English; the page shows them in the user's language and the engine understands both). */
    public const QUICK_PROMPTS = [
        'Show the top 5 risky devices and why.',
        'Summarize today\'s critical findings with confidence.',
        'What safe remediation can run without approval right now?',
        'Which group needs immediate triage and why?',
        'Give me a step-by-step guided fix for a degraded endpoint.',
        'What context is missing before we can auto-remediate?',
    ];

    public function __construct(
        private readonly OpenAiChatClient $openAi,
        private readonly AssistantSchemaValidator $validator,
        private readonly ActionCatalog $actionCatalog,
        private readonly ProtectionOverviewQuery $protectionOverview,
        private readonly ProtectionDeviceQuery $protectionDevices,
        private readonly DeviceProtectionFactsBuilder $protectionFacts,
        private readonly ProtectionActionExecutor $protectionActions
    ) {
    }

    public function ask(array $input, ?User $actor = null): array
    {
        $question = trim((string) ($input['question'] ?? ''));
        $mode = $this->resolveMode((string) ($input['mode'] ?? ''), $question);

        if ($question === '') {
            throw new RuntimeException('Question is required.');
        }

        $device = ! empty($input['device_id']) ? Device::query()->findOrFail($input['device_id']) : null;
        $incident = ! empty($input['incident_id']) ? CorrelatedIncident::query()->findOrFail($input['incident_id']) : null;
        $group = ! empty($input['group_id']) ? DeviceGroup::query()->findOrFail($input['group_id']) : null;
        $package = ! empty($input['package_id']) ? PackageModel::query()->findOrFail($input['package_id']) : null;
        $inferredScope = $this->inferScopeFromQuestion($question);

        if (! $device && ! empty($inferredScope['device_id'])) {
            $device = Device::query()->find($inferredScope['device_id']);
        }
        if (! $group && ! empty($inferredScope['group_id'])) {
            $group = DeviceGroup::query()->find($inferredScope['group_id']);
        }
        if (! $package && ! empty($inferredScope['package_id'])) {
            $package = PackageModel::query()->find($inferredScope['package_id']);
        }

        $conversation = ! empty($input['conversation_id'])
            ? OperatorConversation::query()->findOrFail($input['conversation_id'])
            : null;

        if (! $conversation) {
            $conversation = OperatorConversation::query()->create([
                'id' => (string) Str::uuid(),
                'tenant_id' => $device?->tenant_id
                    ?? $incident?->tenant_id
                    ?? $group?->tenant_id
                    ?? $package?->tenant_id,
                'operator_user_id' => $actor?->id,
                'title' => mb_substr($question, 0, 120),
                'scope' => $this->mergeConversationScope([], $device, $incident, $group, $package),
                'status' => 'active',
                'last_message_at' => now(),
            ]);
        } else {
            $scope = is_array($conversation->scope) ? $conversation->scope : [];
            $nextScope = $this->mergeConversationScope($scope, $device, $incident, $group, $package);
            if ($nextScope !== $scope) {
                $conversation->update(['scope' => $nextScope]);
            }
        }

        $scope = is_array($conversation->scope) ? $conversation->scope : [];
        if (! $device && ! empty($scope['device_id'])) {
            $device = Device::query()->find($scope['device_id']);
        }
        if (! $incident && ! empty($scope['incident_id'])) {
            $incident = CorrelatedIncident::query()->find($scope['incident_id']);
        }
        if (! $group && ! empty($scope['group_id'])) {
            $group = DeviceGroup::query()->find($scope['group_id']);
        }
        if (! $package && ! empty($scope['package_id'])) {
            $package = PackageModel::query()->find($scope['package_id']);
        }

        $historyLimit = max(2, (int) config('services.openai.assistant_history_messages', 8));
        $historyMessages = $this->loadConversationMessages($conversation->id, $historyLimit);
        $effectiveQuestion = $this->resolveEffectiveQuestion($question, $historyMessages);

        $health = $device
            ? DeviceHealthScore::query()->where('device_id', $device->id)->latest('scored_at')->first()
            : null;
        $healthSnapshot = $device
            ? DeviceHealthSnapshot::query()
                ->where('device_id', $device->id)
                ->orderByDesc('snapshot_at')
                ->orderByDesc('created_at')
                ->first()
            : null;
        $risk = $device
            ? DeviceRiskScore::query()->where('device_id', $device->id)->latest('scored_at')->first()
            : null;
        $findings = $device
            ? ThreatFinding::query()
                ->where('device_id', $device->id)
                ->whereIn('status', ['open', 'investigating'])
                ->latest('last_seen_at')
                ->limit(10)
                ->get()
            : collect();

        $groupContext = $group ? $this->groupContext($group) : null;
        $packageContext = $package ? $this->packageContext($package) : null;
        $fleetContext = $this->fleetContext($effectiveQuestion);
        $protectionContext = $this->protectionContext($device);

        $session = AssistantSession::query()->create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $conversation->tenant_id,
            'conversation_id' => $conversation->id,
            'mode' => $mode,
            'context_hash' => hash('sha256', json_encode([
                'device_id' => $device?->id,
                'incident_id' => $incident?->id,
                'group_id' => $group?->id,
                'package_id' => $package?->id,
                'question' => $question,
                'effective_question' => $effectiveQuestion,
                'history_count' => count($historyMessages),
            ], JSON_THROW_ON_ERROR)),
            'status' => 'running',
            'started_at' => now(),
        ]);

        AssistantMessage::query()->create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $conversation->tenant_id,
            'session_id' => $session->id,
            'role' => 'user',
            'content' => $question,
            'citations' => [],
            'token_usage' => [],
            'created_at' => now(),
        ]);

        $context = [
            'mode' => $mode,
            'question' => $effectiveQuestion,
            'raw_question' => $question,
            'conversation_scope' => $this->mergeConversationScope($scope, $device, $incident, $group, $package),
            'conversation_history' => $historyMessages,
            'device' => $device ? [
                'id' => $device->id,
                'hostname' => $device->hostname,
                'os_name' => $device->os_name,
                'os_version' => $device->os_version,
                'status' => $device->presence(),
            ] : null,
            'group' => $groupContext,
            'package' => $packageContext,
            'fleet' => $fleetContext,
            'protection' => $protectionContext,
            'incident' => $incident ? [
                'id' => $incident->id,
                'title' => $incident->title,
                'summary' => $incident->summary,
                'severity' => $incident->severity,
            ] : null,
            'health' => $health ? [
                'score' => $health->score,
                'band' => $health->band,
                'contributors' => $health->contributors,
            ] : null,
            'telemetry' => $this->telemetryContext($healthSnapshot?->raw_payload),
            'risk' => $risk ? [
                'score' => $risk->score,
                'severity' => $risk->severity,
                'factor_breakdown' => $risk->factor_breakdown,
            ] : null,
            'findings' => $findings->map(fn (ThreatFinding $finding) => [
                'id' => $finding->id,
                'type' => $finding->finding_type,
                'severity' => $finding->severity,
                'summary' => data_get($finding->evidence ?? [], 'summary', $finding->finding_type),
                'confidence' => $finding->confidence,
            ])->values()->all(),
            'action_catalog' => $this->actionCatalog->all(),
            'allowed_action_catalog' => array_keys($this->actionCatalog->all()),
        ];

        $investigation = AiInvestigation::query()->create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $conversation->tenant_id,
            'incident_id' => $incident?->id,
            'device_id' => $device?->id,
            'requested_by_user_id' => $actor?->id,
            'mode' => $mode,
            'prompt_version' => 'v2',
            'model' => (string) config('services.openai.assistant_model', config('services.openai.model', 'gpt-4o-mini')),
            'context_hash' => $session->context_hash,
            'token_usage' => [],
            'status' => 'running',
            'started_at' => now(),
        ]);

        $answer = $this->deterministicFallback($context);
        $tokenUsage = [];
        $model = 'deterministic-fallback';

        if ($this->openAi->isConfigured()) {
            try {
                $promptMessages = $this->buildOpenAiPromptMessages($context, $historyMessages, $question, $mode);
                $response = $this->openAi->generateJson($promptMessages, [
                    'model' => (string) config('services.openai.assistant_model', config('services.openai.model', 'gpt-4o-mini')),
                    'fallback_model' => (string) config('services.openai.assistant_fallback_model', config('services.openai.model', 'gpt-4o-mini')),
                ]);
                $answer = $this->validator->validate($response['payload']);
                $answer = $this->sanitizeRecommendedActions($answer, $device?->id);
                $answer = $this->backfillGroundingFromFallback($answer, $context);
                if ($this->isLowInformationAnswer($answer, $context)) {
                    $fallback = $this->deterministicFallback($context);
                    $answer = $this->mergeWithFallbackAnswer($answer, $fallback);
                    $answer['context_gaps'][] = 'Model response was generic; grounded fleet snapshot fallback was applied.';
                }
                $tokenUsage = is_array($response['token_usage'] ?? null) ? $response['token_usage'] : [];
                $model = (string) ($response['model'] ?? $model);
            } catch (\Throwable $exception) {
                Log::warning('Assistant OpenAI request failed; using deterministic fallback.', [
                    'conversation_id' => $conversation->id,
                    'session_id' => $session->id,
                    'investigation_id' => $investigation->id,
                    'error_class' => get_class($exception),
                    'error_message' => $exception->getMessage(),
                ]);
                $exposeProviderError = (bool) config('services.openai.assistant_expose_provider_errors', false);
                $answer['context_gaps'][] = $exposeProviderError
                    ? 'AI model call failed: '.$exception->getMessage()
                    : 'AI model call failed; the built-in rule-based answer was used.';
            }
        } else {
            $answer['context_gaps'][] = 'No AI model is configured (Rule-based mode); the built-in rule-based answer was used.';
        }

        // Whatever produced the answer, it may not present the device in scope as protected unless the protection engine
        // confirmed it (display status "protected").
        $answer = $this->guardProtectionClaims($answer, $context);

        $investigation->update([
            'model' => $model,
            'token_usage' => $tokenUsage,
            'status' => 'completed',
            'completed_at' => now(),
        ]);

        $recommendation = AiRecommendation::query()->create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $conversation->tenant_id,
            'investigation_id' => $investigation->id,
            'reasoning_summary' => (string) $answer['reasoning_summary'],
            'evidence' => $answer['citations'],
            'confidence_score' => (float) $answer['confidence_score'],
            'risk_level' => (string) $answer['risk_level'],
            'recommended_actions' => $answer['recommended_actions'],
            'why_this_action' => (string) ($answer['why_this_action'] ?? $answer['reasoning_summary']),
            'rollback_possible' => (bool) ($answer['rollback_possible'] ?? false),
            'approval_required' => (bool) ($answer['approval_required'] ?? true),
            'status' => 'generated',
        ]);

        AssistantMessage::query()->create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $conversation->tenant_id,
            'session_id' => $session->id,
            'role' => 'assistant',
            'content' => (string) $answer['reasoning_summary'],
            'citations' => $answer['citations'],
            'token_usage' => $tokenUsage,
            'created_at' => now(),
        ]);

        $session->update([
            'status' => 'completed',
            'ended_at' => now(),
        ]);
        $conversation->update(['last_message_at' => now()]);

        return [
            'conversation_id' => $conversation->id,
            'session_id' => $session->id,
            'investigation_id' => $investigation->id,
            'recommendation_id' => $recommendation->id,
            'answer' => $answer,
        ];
    }

    /**
     * @param  array<int,array{role:string,content:string}>  $historyMessages
     * @return array<int,array{role:string,content:string}>
     */
    private function buildOpenAiPromptMessages(array $context, array $historyMessages, string $question, string $mode): array
    {
        $modelContext = $this->compactContextForModel($context);
        $modeDirective = match ($mode) {
            'guided_fix' => 'Prioritize safe and reversible steps with explicit approval requirements and guardrails.',
            'recommend' => 'Focus on prioritized actions and operator decision support.',
            'explain' => 'Focus on diagnosis clarity and explain cause/evidence in plain language.',
            default => 'Focus on incident triage and risk-grounded next steps.',
        };

        $messages = [
            [
                'role' => 'system',
                'content' => 'You are DMS AI Ops Assistant for endpoint intelligence. Use only provided context and conversation history. Never claim access to data not present in context.',
            ],
            [
                'role' => 'system',
                'content' => 'Return strict JSON with these top-level keys only: reasoning_summary, known_facts, inferences, confidence_score, risk_level, recommended_actions, why_this_action, rollback_possible, approval_required, requires_human_review, context_gaps, citations. No markdown.',
            ],
            [
                'role' => 'system',
                'content' => 'Quality policy: every known_fact and inference must be grounded in citations. If context is missing or ambiguous, include explicit context_gaps instead of guessing. recommended_actions action_type MUST be one of allowed_action_catalog.',
            ],
            [
                'role' => 'system',
                'content' => 'Answer policy: do not restate user intent. reasoning_summary must include concrete context details (counts, risk levels, or entity names) when available. If user says short follow-up words like "yes", continue the prior topic from conversation history.',
            ],
            [
                'role' => 'system',
                'content' => 'Protection policy: Workstation Protection (reboot-to-restore) facts are in context.protection (read-only, from stored reports). Never state or imply that a device is protected, frozen or restored on restart unless context.protection.device.display_status is exactly "protected"; a requested mode, an applied policy or an old report does not prove protection. If context.protection.device is missing or its reported value is false, say its protection status is unknown. The only protection action types you may recommend are protection_refresh_status, protection_collect_diagnostics and protection_refreeze: device scope only, no arguments, and protection_refreeze only when context.protection.device.refreeze_applicable is true. A device that uses the native driver (context.protection.device.native_driver) is protected only when display_status says so: a failed volume, an exhausted overlay, test signing off or an unreachable control device are problems to report, never proof of protection. Thawing, restarts or shutdowns, Wake-on-LAN, user notifications, maintenance windows, protection configuration, engine install or uninstall, the console password and recovery actions are never available to you: do not recommend them or offer to perform them.',
            ],
            [
                'role' => 'system',
                'content' => 'Mode directive: '.$modeDirective,
            ],
            [
                'role' => 'system',
                'content' => 'Authoritative context JSON: '.json_encode($modelContext, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ],
        ];

        foreach ($historyMessages as $message) {
            $messages[] = [
                'role' => $message['role'],
                'content' => $message['content'],
            ];
        }

        $messages[] = [
            'role' => 'user',
            'content' => $question,
        ];

        return $messages;
    }

    private function compactContextForModel(array $context): array
    {
        $modelContext = $context;

        // The protection block is bounded by construction (protectionContext) and keeps its structure; the generic
        // depth-limited truncation below would flatten it to "[truncated]".
        $protection = $modelContext['protection'] ?? null;
        unset($modelContext['conversation_history'], $modelContext['raw_question'], $modelContext['protection']);
        if (is_array($modelContext['findings'] ?? null)) {
            $modelContext['findings'] = array_values(array_slice($modelContext['findings'], 0, 6));
        }

        if (is_array($modelContext['fleet'] ?? null)) {
            if (is_array($modelContext['fleet']['top_risky_devices'] ?? null)) {
                $modelContext['fleet']['top_risky_devices'] = array_values(array_slice($modelContext['fleet']['top_risky_devices'], 0, 5));
            }
            if (is_array($modelContext['fleet']['groups'] ?? null)) {
                $modelContext['fleet']['groups'] = array_values(array_slice($modelContext['fleet']['groups'], 0, 5));
            }
            if (is_array($modelContext['fleet']['packages'] ?? null)) {
                $modelContext['fleet']['packages'] = array_values(array_slice($modelContext['fleet']['packages'], 0, 5));
            }
        }

        if (is_array($modelContext['telemetry'] ?? null)) {
            $modelContext['telemetry'] = $this->truncateForModel($modelContext['telemetry'], 5, 0);
        }

        $compacted = $this->truncateForModel($modelContext, 12, 0);
        if (is_array($protection)) {
            $compacted['protection'] = $protection;
        }

        return $compacted;
    }

    private function truncateForModel(mixed $value, int $maxItems, int $depth): mixed
    {
        if ($depth >= 4) {
            return '[truncated]';
        }

        if (is_string($value)) {
            return mb_strlen($value) > 600 ? (mb_substr($value, 0, 600).'...') : $value;
        }

        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return collect($value)
                ->take($maxItems)
                ->map(fn (mixed $item): mixed => $this->truncateForModel($item, $maxItems, $depth + 1))
                ->values()
                ->all();
        }

        $compacted = [];
        foreach (array_slice($value, 0, $maxItems, true) as $key => $item) {
            $compacted[$key] = $this->truncateForModel($item, $maxItems, $depth + 1);
        }

        return $compacted;
    }

    /**
     * @param  array<int,array{role:string,content:string}>  $historyMessages
     */
    private function resolveEffectiveQuestion(string $question, array $historyMessages): string
    {
        $question = $this->canonicalQuestion($question);
        $trimmed = trim($question);
        if ($trimmed === '') {
            return $question;
        }

        $normalized = strtolower($trimmed);
        $shortFollowUps = ['yes', 'yeah', 'yep', 'ok', 'okay', 'sure', 'continue', 'go on', 'more', 'details'];
        if (! in_array($normalized, $shortFollowUps, true)) {
            return $question;
        }

        $priorUserMessage = collect($historyMessages)
            ->reverse()
            ->first(function (array $message) use ($normalized): bool {
                if (($message['role'] ?? '') !== 'user') {
                    return false;
                }

                $content = strtolower(trim($this->canonicalQuestion((string) ($message['content'] ?? ''))));

                return $content !== '' && $content !== $normalized;
            });

        if (! is_array($priorUserMessage)) {
            return $question;
        }

        return $this->canonicalQuestion((string) ($priorUserMessage['content'] ?? $question));
    }

    /**
     * A suggested question that the page showed in another language, put back to its English text, which the built-in engine reads. The
     * stored message keeps the words the person saw; any other question is returned as it is.
     */
    private function canonicalQuestion(string $question): string
    {
        $typed = mb_strtolower(trim($question));
        if ($typed === '' || strlen($question) === mb_strlen($question)) {
            return $question;
        }
        $localizer = new \App\Support\UiTextLocalizer;
        foreach (array_keys(\App\Support\LocaleManager::supported()) as $locale) {
            if ($locale === 'en') {
                continue;
            }
            foreach (self::QUICK_PROMPTS as $english) {
                if (mb_strtolower(trim($localizer->translatePlain($english, $locale)['text'])) === $typed) {
                    return $english;
                }
            }
        }

        return $question;
    }

    private function isLowInformationAnswer(array $answer, array $context): bool
    {
        $summary = strtolower(trim((string) ($answer['reasoning_summary'] ?? '')));
        if ($summary === '') {
            return true;
        }

        $genericMarkers = [
            'the inquiry',
            'the user is inquiring',
            'does not provide specific context',
            'seeks to identify',
            'indicating a need',
        ];
        foreach ($genericMarkers as $marker) {
            if (str_contains($summary, $marker)) {
                return true;
            }
        }

        $knownFacts = is_array($answer['known_facts'] ?? null) ? $answer['known_facts'] : [];
        $inferences = is_array($answer['inferences'] ?? null) ? $answer['inferences'] : [];
        $recommendedActions = is_array($answer['recommended_actions'] ?? null) ? $answer['recommended_actions'] : [];

        $topRiskHostnames = collect(data_get($context, 'fleet.top_risky_devices', []))
            ->map(static fn (mixed $row): string => strtolower(trim((string) data_get($row, 'hostname', ''))))
            ->filter(static fn (string $hostname): bool => $hostname !== '')
            ->values();

        $containsConcreteHostname = $topRiskHostnames->contains(
            fn (string $hostname): bool => str_contains($summary, $hostname)
        );
        $hasConcreteSummarySignal = preg_match('/\d/', $summary) === 1
            || $containsConcreteHostname
            || (data_get($context, 'device.hostname') && str_contains($summary, strtolower((string) data_get($context, 'device.hostname'))));

        if (! $hasConcreteSummarySignal && count($knownFacts) <= 1 && count($recommendedActions) === 0 && count($inferences) === 0) {
            return true;
        }

        return false;
    }

    private function mergeWithFallbackAnswer(array $answer, array $fallback): array
    {
        $answer['reasoning_summary'] = (string) ($fallback['reasoning_summary'] ?? $answer['reasoning_summary'] ?? '');
        $answer['known_facts'] = $fallback['known_facts'] ?? [];
        $answer['inferences'] = ($answer['inferences'] ?? []) === [] ? ($fallback['inferences'] ?? []) : $answer['inferences'];
        $answer['recommended_actions'] = ($answer['recommended_actions'] ?? []) === [] ? ($fallback['recommended_actions'] ?? []) : $answer['recommended_actions'];
        $answer['why_this_action'] = ($answer['recommended_actions'] ?? []) === []
            ? (string) ($fallback['why_this_action'] ?? $answer['why_this_action'] ?? '')
            : (string) ($answer['why_this_action'] ?? '');
        $answer['rollback_possible'] = (bool) (($answer['rollback_possible'] ?? false) || ($fallback['rollback_possible'] ?? false));
        $answer['approval_required'] = (bool) (($answer['approval_required'] ?? false) || ($fallback['approval_required'] ?? false));
        $answer['risk_level'] = (string) ($fallback['risk_level'] ?? $answer['risk_level'] ?? 'medium');
        $answer['confidence_score'] = max((float) ($answer['confidence_score'] ?? 0), (float) ($fallback['confidence_score'] ?? 0));
        $answer['citations'] = array_values(array_unique(array_merge(
            is_array($answer['citations'] ?? null) ? $answer['citations'] : [],
            is_array($fallback['citations'] ?? null) ? $fallback['citations'] : []
        )));

        return $answer;
    }

    private function resolveMode(string $requestedMode, string $question): string
    {
        $requestedMode = trim($requestedMode);
        if (in_array($requestedMode, ['explain', 'investigate', 'recommend', 'guided_fix'], true)) {
            return $requestedMode;
        }

        $normalizedQuestion = strtolower($question);
        if (
            str_contains($normalizedQuestion, 'fix')
            || str_contains($normalizedQuestion, 'resolve')
            || str_contains($normalizedQuestion, 'remediate')
            || str_contains($normalizedQuestion, 'how do i')
        ) {
            return 'guided_fix';
        }

        if (
            str_contains($normalizedQuestion, 'recommend')
            || str_contains($normalizedQuestion, 'next step')
            || str_contains($normalizedQuestion, 'what should')
            || str_contains($normalizedQuestion, 'should we')
        ) {
            return 'recommend';
        }

        if (
            str_contains($normalizedQuestion, 'explain')
            || str_contains($normalizedQuestion, 'why ')
            || str_contains($normalizedQuestion, 'what happened')
        ) {
            return 'explain';
        }

        return 'investigate';
    }

    /**
     * @return array{device_id?:string,group_id?:string,package_id?:string}
     */
    private function inferScopeFromQuestion(string $question): array
    {
        $matches = $this->discoverQuestionMatches($question);
        $normalizedQuestion = strtolower($question);
        $scope = [];

        $deviceMatches = collect($matches['devices'] ?? [])->filter(function (array $device) use ($normalizedQuestion): bool {
            return $this->questionContainsEntity($normalizedQuestion, (string) ($device['hostname'] ?? ''))
                || $this->questionContainsEntity($normalizedQuestion, (string) ($device['id'] ?? ''));
        })->values();
        if ($deviceMatches->count() === 1) {
            $scope['device_id'] = (string) data_get($deviceMatches->first(), 'id');
        }

        $groupMatches = collect($matches['groups'] ?? [])->filter(function (array $group) use ($normalizedQuestion): bool {
            return $this->questionContainsEntity($normalizedQuestion, (string) ($group['name'] ?? ''))
                || $this->questionContainsEntity($normalizedQuestion, (string) ($group['id'] ?? ''));
        })->values();
        if ($groupMatches->count() === 1) {
            $scope['group_id'] = (string) data_get($groupMatches->first(), 'id');
        }

        $packageMatches = collect($matches['packages'] ?? [])->filter(function (array $package) use ($normalizedQuestion): bool {
            return $this->questionContainsEntity($normalizedQuestion, (string) ($package['name'] ?? ''))
                || $this->questionContainsEntity($normalizedQuestion, (string) ($package['slug'] ?? ''))
                || $this->questionContainsEntity($normalizedQuestion, (string) ($package['id'] ?? ''));
        })->values();
        if ($packageMatches->count() === 1) {
            $scope['package_id'] = (string) data_get($packageMatches->first(), 'id');
        }

        return $scope;
    }

    private function questionContainsEntity(string $normalizedQuestion, string $candidate): bool
    {
        $candidate = strtolower(trim($candidate));
        if ($candidate === '' || mb_strlen($candidate) < 3) {
            return false;
        }

        return str_contains($normalizedQuestion, $candidate);
    }

    private function sanitizeRecommendedActions(array $answer, ?string $defaultDeviceId = null): array
    {
        $actions = [];
        $dropped = 0;
        $protectionNotes = [];

        foreach ($answer['recommended_actions'] ?? [] as $action) {
            $actionType = $this->canonicalizeActionType((string) ($action['action_type'] ?? ''), $action);

            if ($actionType === '' || ! $this->actionCatalog->has($actionType)) {
                $dropped++;
                continue;
            }

            $targetScope = is_array($action['target_scope'] ?? null) ? $action['target_scope'] : [];
            if (($targetScope['type'] ?? null) === null && $defaultDeviceId) {
                $targetScope = [
                    'type' => 'device',
                    'id' => $defaultDeviceId,
                ];
            }

            $arguments = is_array($action['arguments'] ?? null) ? $action['arguments'] : [];
            $rollbackPossible = (bool) ($action['rollback_possible'] ?? false);
            $approvalRequired = (bool) ($action['approval_required'] ?? (bool) data_get($this->actionCatalog->get($actionType), 'approval_required', false));

            // Workstation Protection: one device, parameters fixed server-side, always human-approved, and only where the
            // action applies to the device right now (a re-freeze needs a device that should be protected and is not).
            if (ProtectionAiActions::isVetted($actionType)) {
                $protectionDeviceId = ($targetScope['type'] ?? null) === 'device' && ! empty($targetScope['id'])
                    ? (string) $targetScope['id']
                    : $defaultDeviceId;
                $applicability = $protectionDeviceId !== null && $protectionDeviceId !== ''
                    ? $this->protectionActions->applicability($actionType, $protectionDeviceId)
                    : ['ok' => false, 'code' => 'device_scope_required', 'reason' => 'a protection action needs exactly one device in scope.'];
                if (! $applicability['ok']) {
                    $protectionNotes[] = $actionType.' was not recommended: '.$applicability['reason'];
                    continue;
                }

                $targetScope = ['type' => 'device', 'id' => $protectionDeviceId];
                $arguments = [];
                $rollbackPossible = false;
                $approvalRequired = true;
            }

            $actions[] = [
                'action_type' => $actionType,
                'target_scope' => $targetScope,
                'arguments' => $arguments,
                'why_this_action' => (string) ($action['why_this_action'] ?? $answer['why_this_action'] ?? ''),
                'rollback_possible' => $rollbackPossible,
                'approval_required' => $approvalRequired,
            ];
        }

        if ($dropped > 0) {
            $answer['context_gaps'][] = $dropped.' OpenAI-suggested action(s) were dropped because they are not in the internal action catalog.';
        }
        foreach ($protectionNotes as $note) {
            $answer['context_gaps'][] = $note;
        }

        $answer['recommended_actions'] = $actions;
        $answer['approval_required'] = collect($actions)->contains(fn (array $action): bool => (bool) ($action['approval_required'] ?? false));
        $answer['rollback_possible'] = collect($actions)->contains(fn (array $action): bool => (bool) ($action['rollback_possible'] ?? false));

        if ($actions === [] && trim((string) ($answer['why_this_action'] ?? '')) === '') {
            $answer['why_this_action'] = 'No safe automated action was justified from current context.';
        }

        return $answer;
    }

    private function canonicalizeActionType(string $rawActionType, array $action = []): string
    {
        $normalized = strtolower(trim($rawActionType));
        $normalized = str_replace(['-', ' '], '_', $normalized);

        $map = [
            'restart_services' => 'restart_service',
            'restart_windows_service' => 'restart_service',
            'restart_service' => 'restart_service',
            'kill_process' => 'kill_process',
            'terminate_process' => 'kill_process',
            'end_process' => 'kill_process',
            'clear_temp_files' => 'cleanup_temp_files',
            'cleanup_temp_files' => 'cleanup_temp_files',
            'delete_temp_files' => 'cleanup_temp_files',
            'trigger_updates' => 'trigger_windows_update',
            'trigger_windows_update' => 'trigger_windows_update',
            'run_windows_update' => 'trigger_windows_update',
            'update_windows' => 'trigger_windows_update',
            'rerun_inventory' => 're_run_inventory',
            're_run_inventory' => 're_run_inventory',
            'refresh_inventory' => 're_run_inventory',
            'inventory_refresh' => 're_run_inventory',
            'reenable_security_control' => 're_enable_security_control',
            're_enable_security_control' => 're_enable_security_control',
            'enable_defender' => 're_enable_security_control',
            'run_approved_command' => 'run_approved_command',
            'approved_command' => 'run_approved_command',
            'schedule_restart' => 'schedule_reboot',
            'schedule_reboot' => 'schedule_reboot',
            // Workstation Protection (the only protection actions the assistant has: see ProtectionAiActions). Anything
            // else a model invents (thaw, restart, Wake-on-LAN, ...) maps to nothing and is dropped by the catalog check.
            ProtectionAiActions::REFRESH_STATUS => ProtectionAiActions::REFRESH_STATUS,
            ProtectionAiActions::COLLECT_DIAGNOSTICS => ProtectionAiActions::COLLECT_DIAGNOSTICS,
            ProtectionAiActions::REFREEZE => ProtectionAiActions::REFREEZE,
            'refresh_protection_status' => ProtectionAiActions::REFRESH_STATUS,
            'refresh_protection' => ProtectionAiActions::REFRESH_STATUS,
            'check_protection_status' => ProtectionAiActions::REFRESH_STATUS,
            'protection_status' => ProtectionAiActions::REFRESH_STATUS,
            'collect_protection_diagnostics' => ProtectionAiActions::COLLECT_DIAGNOSTICS,
            'protection_diagnostics' => ProtectionAiActions::COLLECT_DIAGNOSTICS,
            'refreeze' => ProtectionAiActions::REFREEZE,
            're_freeze' => ProtectionAiActions::REFREEZE,
            'refreeze_device' => ProtectionAiActions::REFREEZE,
            're_freeze_device' => ProtectionAiActions::REFREEZE,
            'freeze_device' => ProtectionAiActions::REFREEZE,
        ];

        if (isset($map[$normalized])) {
            return $map[$normalized];
        }

        $why = strtolower(trim((string) ($action['why_this_action'] ?? '')));
        $args = strtolower(json_encode($action['arguments'] ?? [], JSON_UNESCAPED_SLASHES) ?: '');
        $composite = $normalized.' '.$why.' '.$args;

        return match (true) {
            str_contains($composite, 'temp') && str_contains($composite, 'file') => 'cleanup_temp_files',
            str_contains($composite, 'inventory') || str_contains($composite, 'telemetry refresh') => 're_run_inventory',
            str_contains($composite, 'update') && str_contains($composite, 'windows') => 'trigger_windows_update',
            str_contains($composite, 'restart') && str_contains($composite, 'service') => 'restart_service',
            str_contains($composite, 'kill') && str_contains($composite, 'process') => 'kill_process',
            str_contains($composite, 'defender') || str_contains($composite, 'security control') => 're_enable_security_control',
            default => $normalized,
        };
    }

    private function backfillGroundingFromFallback(array $answer, array $context): array
    {
        $fallback = $this->deterministicFallback($context);

        if (($answer['known_facts'] ?? []) === []) {
            $answer['known_facts'] = $fallback['known_facts'];
            $answer['context_gaps'][] = 'Model returned no grounded facts; deterministic facts were used instead.';
        }

        if (($answer['citations'] ?? []) === []) {
            $answer['citations'] = $fallback['citations'];
        }

        return $answer;
    }

    private function mergeConversationScope(
        array $scope,
        ?Device $device,
        ?CorrelatedIncident $incident,
        ?DeviceGroup $group,
        ?PackageModel $package
    ): array {
        $next = is_array($scope) ? $scope : [];
        if ($device) {
            $next['device_id'] = $device->id;
        }
        if ($incident) {
            $next['incident_id'] = $incident->id;
        }
        if ($group) {
            $next['group_id'] = $group->id;
        }
        if ($package) {
            $next['package_id'] = $package->id;
        }

        return array_filter($next, static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * @return array<int,array{role:string,content:string}>
     */
    private function loadConversationMessages(string $conversationId, int $limit = 12): array
    {
        $sessionIds = AssistantSession::query()
            ->where('conversation_id', $conversationId)
            ->orderByDesc('started_at')
            ->limit(60)
            ->pluck('id');

        if ($sessionIds->isEmpty()) {
            return [];
        }

        return AssistantMessage::query()
            ->whereIn('session_id', $sessionIds)
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get(['role', 'content', 'created_at'])
            ->reverse()
            ->map(function (AssistantMessage $message): array {
                $role = in_array($message->role, ['user', 'assistant'], true) ? $message->role : 'assistant';

                return [
                    'role' => $role,
                    'content' => trim((string) $message->content),
                ];
            })
            ->filter(static fn (array $message): bool => $message['content'] !== '')
            ->values()
            ->all();
    }

    private function groupContext(DeviceGroup $group): array
    {
        $memberCount = (int) DB::table('device_group_memberships')
            ->where('device_group_id', $group->id)
            ->count();

        $memberIds = DB::table('device_group_memberships')
            ->where('device_group_id', $group->id)
            ->limit(250)
            ->pluck('device_id');

        $members = $memberIds->isEmpty()
            ? collect()
            : Device::query()
                ->whereIn('id', $memberIds)
                ->get(['id', 'hostname', 'status', 'os_name', 'os_version']);

        $latestRisk = $memberIds->isEmpty()
            ? collect()
            : DeviceRiskScore::query()
                ->whereIn('device_id', $memberIds)
                ->orderByDesc('scored_at')
                ->get(['device_id', 'score', 'severity', 'scored_at'])
                ->unique('device_id');

        return [
            'id' => $group->id,
            'name' => $group->name,
            'description' => $group->description,
            'member_count' => $memberCount,
            'high_risk_member_count' => $latestRisk->filter(fn (DeviceRiskScore $risk): bool => (float) $risk->score >= 60)->count(),
            'member_sample' => $members->take(12)->map(fn (Device $device) => [
                'id' => $device->id,
                'hostname' => $device->hostname,
                'status' => $device->status,
                'os_name' => $device->os_name,
                'os_version' => $device->os_version,
            ])->values()->all(),
        ];
    }

    private function packageContext(PackageModel $package): array
    {
        $versions = PackageVersion::query()
            ->where('package_id', $package->id)
            ->orderByDesc('created_at')
            ->limit(8)
            ->get(['version', 'channel', 'is_deprecated', 'created_at']);

        return [
            'id' => $package->id,
            'name' => $package->name,
            'slug' => $package->slug,
            'publisher' => $package->publisher,
            'package_type' => $package->package_type,
            'is_active' => (bool) $package->is_active,
            'versions' => $versions->map(fn (PackageVersion $version) => [
                'version' => $version->version,
                'channel' => $version->channel,
                'is_deprecated' => (bool) $version->is_deprecated,
                'created_at' => $this->formatDateTime($version->created_at),
            ])->values()->all(),
        ];
    }

    private function fleetContext(string $question): array
    {
        $deviceCount = Device::query()->count();
        // Online means a recent check-in (the shared presence rule), not the stored status column that stays "online" after a PC goes away.
        $onlineDeviceCount = Device::query()->whereNotIn('status', ['pending', 'quarantined'])->where('last_seen_at', '>', now()->subMinutes(Device::onlineWindowMinutes()))->count();
        $groupCount = DeviceGroup::query()->count();
        $packageCount = PackageModel::query()->count();
        $activePackageCount = PackageModel::query()->where('is_active', true)->count();

        $recentRisk = DeviceRiskScore::query()
            ->orderByDesc('scored_at')
            ->limit(300)
            ->get(['device_id', 'score', 'severity', 'scored_at']);
        $topRisk = $recentRisk
            ->sortByDesc(fn (DeviceRiskScore $row): float => (float) $row->score)
            ->unique('device_id')
            ->take(8)
            ->values();
        $topRiskDeviceNames = Device::query()
            ->whereIn('id', $topRisk->pluck('device_id')->values())
            ->pluck('hostname', 'id');

        $groupRows = DeviceGroup::query()
            ->orderByDesc('updated_at')
            ->limit(8)
            ->get(['id', 'name']);
        $groupMemberCounts = $groupRows->isEmpty()
            ? collect()
            : DB::table('device_group_memberships')
                ->selectRaw('device_group_id, COUNT(*) as member_count')
                ->whereIn('device_group_id', $groupRows->pluck('id')->values())
                ->groupBy('device_group_id')
                ->pluck('member_count', 'device_group_id');

        $packageRows = PackageModel::query()
            ->orderByDesc('updated_at')
            ->limit(8)
            ->get(['id', 'name', 'slug', 'publisher', 'package_type', 'is_active']);
        $latestVersions = $packageRows->isEmpty()
            ? collect()
            : PackageVersion::query()
                ->whereIn('package_id', $packageRows->pluck('id')->values())
                ->orderByDesc('created_at')
                ->get(['package_id', 'version', 'channel', 'created_at'])
                ->groupBy('package_id')
                ->map(fn ($rows) => $rows->first());

        return [
            'counts' => [
                'devices_total' => $deviceCount,
                'devices_online' => $onlineDeviceCount,
                'groups_total' => $groupCount,
                'packages_total' => $packageCount,
                'packages_active' => $activePackageCount,
                'open_findings_total' => ThreatFinding::query()->where('status', 'open')->count(),
            ],
            'top_risky_devices' => $topRisk->map(fn (DeviceRiskScore $row): array => [
                'device_id' => $row->device_id,
                'hostname' => $topRiskDeviceNames[$row->device_id] ?? null,
                'score' => (float) $row->score,
                'severity' => (string) $row->severity,
                'scored_at' => $this->formatDateTime($row->scored_at),
            ])->values()->all(),
            'groups' => $groupRows->map(fn (DeviceGroup $group): array => [
                'id' => $group->id,
                'name' => $group->name,
                'member_count' => (int) ($groupMemberCounts[$group->id] ?? 0),
            ])->values()->all(),
            'packages' => $packageRows->map(function (PackageModel $package) use ($latestVersions): array {
                /** @var PackageVersion|null $latest */
                $latest = $latestVersions->get($package->id);

                return [
                    'id' => $package->id,
                    'name' => $package->name,
                    'slug' => $package->slug,
                    'publisher' => $package->publisher,
                    'package_type' => $package->package_type,
                    'is_active' => (bool) $package->is_active,
                    'latest_version' => $latest?->version,
                    'latest_channel' => $latest?->channel,
                ];
            })->values()->all(),
            'question_matches' => $this->discoverQuestionMatches($question),
        ];
    }

    private function discoverQuestionMatches(string $question): array
    {
        $tokens = $this->tokenizeQuestion($question);
        if ($tokens === []) {
            return [
                'tokens' => [],
                'devices' => [],
                'groups' => [],
                'packages' => [],
            ];
        }

        $devices = Device::query()
            ->where(function ($query) use ($tokens): void {
                foreach ($tokens as $token) {
                    $like = '%'.$token.'%';
                    $query
                        ->orWhere('hostname', 'like', $like)
                        ->orWhere('serial_number', 'like', $like)
                        ->orWhere('os_name', 'like', $like);
                }
            })
            ->limit(5)
            ->get(['id', 'hostname', 'status', 'os_name']);

        $groups = DeviceGroup::query()
            ->where(function ($query) use ($tokens): void {
                foreach ($tokens as $token) {
                    $like = '%'.$token.'%';
                    $query
                        ->orWhere('name', 'like', $like)
                        ->orWhere('description', 'like', $like);
                }
            })
            ->limit(5)
            ->get(['id', 'name']);

        $packages = PackageModel::query()
            ->where(function ($query) use ($tokens): void {
                foreach ($tokens as $token) {
                    $like = '%'.$token.'%';
                    $query
                        ->orWhere('name', 'like', $like)
                        ->orWhere('slug', 'like', $like)
                        ->orWhere('publisher', 'like', $like);
                }
            })
            ->limit(5)
            ->get(['id', 'name', 'slug', 'publisher']);

        return [
            'tokens' => $tokens,
            'devices' => $devices->map(fn (Device $device): array => [
                'id' => $device->id,
                'hostname' => $device->hostname,
                'status' => $device->status,
                'os_name' => $device->os_name,
            ])->values()->all(),
            'groups' => $groups->map(fn (DeviceGroup $group): array => [
                'id' => $group->id,
                'name' => $group->name,
            ])->values()->all(),
            'packages' => $packages->map(fn (PackageModel $package): array => [
                'id' => $package->id,
                'name' => $package->name,
                'slug' => $package->slug,
                'publisher' => $package->publisher,
            ])->values()->all(),
        ];
    }

    /**
     * @return array<int,string>
     */
    private function tokenizeQuestion(string $question): array
    {
        if (! preg_match_all('/[a-z0-9._-]{3,}/i', $question, $matches)) {
            return [];
        }

        return collect($matches[0] ?? [])
            ->map(fn (mixed $token): string => strtolower(trim((string) $token)))
            ->filter(fn (string $token): bool => $token !== '')
            ->unique()
            ->take(10)
            ->values()
            ->all();
    }

    private function formatDateTime(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }

        if (is_string($value) && trim($value) !== '') {
            return $value;
        }

        return null;
    }

    private function telemetryContext(?array $rawPayload): ?array
    {
        if (! is_array($rawPayload) || $rawPayload === []) {
            return null;
        }

        $redactBehaviorDetails = (bool) config('services.openai.assistant_redact_behavior_details', true);
        $recentEvents = collect(data_get($rawPayload, 'behavior_summary.recent_events', []))
            ->filter(fn (mixed $row): bool => is_array($row))
            ->take(200);
        $topEventTypes = $recentEvents
            ->groupBy(fn (array $event): string => (string) ($event['event_type'] ?? 'unknown'))
            ->map(fn ($events): int => count($events))
            ->sortDesc()
            ->take(12)
            ->toArray();
        $sampledProcesses = $recentEvents
            ->map(fn (array $event): string => strtolower(trim((string) ($event['process_name'] ?? ''))))
            ->filter(fn (string $name): bool => $name !== '')
            ->unique()
            ->take(8)
            ->values()
            ->all();

        return [
            'identity' => data_get($rawPayload, 'identity'),
            'system_health_and_performance' => [
                'cpu_usage_percent' => data_get($rawPayload, 'windows_telemetry.system_health_and_performance.cpu_usage_percent'),
                'memory_usage_percent' => data_get($rawPayload, 'windows_telemetry.system_health_and_performance.memory_usage_percent'),
                'uptime_seconds' => data_get($rawPayload, 'windows_telemetry.system_health_and_performance.uptime_seconds'),
                'boot_time_utc' => data_get($rawPayload, 'windows_telemetry.system_health_and_performance.boot_time_utc'),
                'disk_space_per_drive' => data_get($rawPayload, 'windows_telemetry.system_health_and_performance.disk_space_per_drive'),
                'frequent_crashes_24h' => data_get($rawPayload, 'windows_telemetry.system_health_and_performance.frequent_crashes_24h'),
                'service_failures_24h' => data_get($rawPayload, 'windows_telemetry.system_health_and_performance.service_failures_24h'),
            ],
            'security_posture' => [
                'microsoft_defender_status' => data_get($rawPayload, 'windows_telemetry.security_posture.microsoft_defender_status'),
                'firewall_status' => data_get($rawPayload, 'windows_telemetry.security_posture.firewall_status'),
                'bitlocker_encryption_status' => data_get($rawPayload, 'windows_telemetry.security_posture.bitlocker_encryption_status'),
                'windows_update_status' => data_get($rawPayload, 'windows_telemetry.security_posture.windows_update_status'),
                'local_admin_accounts' => data_get($rawPayload, 'windows_telemetry.security_posture.local_admin_accounts'),
            ],
            'authentication_and_user_activity' => [
                'login_events' => data_get($rawPayload, 'windows_telemetry.authentication_and_user_activity.login_events'),
                'failed_auth_bursts' => data_get($rawPayload, 'windows_telemetry.authentication_and_user_activity.failed_auth_bursts'),
            ],
            'network_telemetry' => [
                'frequent_outbound_destinations_count' => count(data_get($rawPayload, 'windows_telemetry.network_telemetry.frequent_outbound_destinations', [])),
                'unusual_external_communication_count' => count(data_get($rawPayload, 'windows_telemetry.network_telemetry.unusual_external_communication', [])),
                'network_profile' => data_get($rawPayload, 'windows_telemetry.network_telemetry.network_profile'),
            ],
            'configuration_and_policy_state' => data_get($rawPayload, 'windows_telemetry.configuration_and_policy_state'),
            'smart_operational_data' => data_get($rawPayload, 'windows_telemetry.smart_operational_data'),
            'behavior_summary' => [
                'recent_event_count' => data_get($rawPayload, 'behavior_summary.recent_event_count'),
                'top_event_types' => $topEventTypes,
                'sampled_processes' => $sampledProcesses,
                'recent_events' => $redactBehaviorDetails
                    ? []
                    : $recentEvents->map(fn (array $event): array => [
                        'event_type' => (string) ($event['event_type'] ?? ''),
                        'occurred_at' => (string) ($event['occurred_at'] ?? ''),
                        'process_name' => (string) ($event['process_name'] ?? ''),
                    ])->values()->all(),
            ],
            'telemetry_coverage' => data_get($rawPayload, 'telemetry_coverage'),
        ];
    }

    /**
     * Read-only Workstation Protection context: a fleet summary (ProtectionOverviewQuery) when any device has reported
     * protection data, plus the protection state of the device in scope (ProtectionDeviceQuery::detail). Everything
     * comes from stored reports. A device without protection data is described as exactly that ("reported": false,
     * status "unknown"): the assistant must say its status is unknown, never that it is protected.
     *
     * The block stays small and shallow on purpose: it is sent to the model as-is.
     *
     * @return array<string,mixed>|null null when there is nothing to say (no protection data in the fleet, no device in scope)
     */
    private function protectionContext(?Device $device): ?array
    {
        $context = [
            'rule' => 'A device is protected only when its display_status is exactly "protected" (confirmed by the protection engine). A requested mode, an applied policy, "frozen" or an old report do not prove it.',
        ];

        try {
            $metrics = $this->protectionOverview->metrics();
            if ((int) ($metrics['reported'] ?? 0) > 0) {
                $context['fleet'] = array_intersect_key($metrics, array_flip([
                    'total_enrolled', 'reported', 'protection_capable', 'protected', 'unprotected', 'maintenance', 'pending_restart',
                    'offline', 'unsupported', 'error', 'unknown', 'overlay_warnings', 'engine_installed',
                    'native_devices', 'native_failed_devices',
                ]));
                $context['attention_devices'] = collect($this->protectionDevices->paginate(['status' => 'unprotected,error,pending_restart'], 6)->items())
                    ->map(fn (array $row): array => [
                        'device_id' => $row['device_id'],
                        'hostname' => $row['hostname'],
                        'display_status' => $row['display_status'],
                        'requested_mode' => $row['requested_mode'],
                        'overlay_status' => data_get($row, 'overlay.status'),
                    ])
                    ->values()
                    ->all();
            }

            if ($device !== null) {
                $context['device'] = $this->protectionDeviceContext($device);
            }
        } catch (\Throwable $exception) {
            Log::warning('Assistant protection context could not be built; continuing without it.', [
                'error_class' => get_class($exception),
                'error_message' => $exception->getMessage(),
            ]);

            return null;
        }

        return count($context) > 1 ? $context : null;
    }

    /**
     * Compact, read-only native kernel driver facts for the model. A failed volume or an exhausted overlay is a problem to
     * report; none of these facts proves protection.
     *
     * @return array<string,mixed>|null
     */
    private function nativeDriverContext(mixed $native): ?array
    {
        if (! is_array($native) || (($native['present'] ?? false) !== true && ($native['active'] ?? false) !== true)) {
            return null;
        }

        return [
            'active' => (bool) ($native['active'] ?? false),
            'driver_version' => $native['driver_version'] ?? null,
            'test_signing' => $native['test_signing'] ?? null,
            'control_device' => $native['control_device'] ?? null,
            'attach_failures' => $native['attach_failures'] ?? null,
            'failed_volumes' => array_slice((array) ($native['failed_volumes'] ?? []), 0, 8),
            'worst_overlay_status' => $native['worst_overlay_status'] ?? null,
            'warnings' => collect($native['warnings'] ?? [])->pluck('code')->take(6)->values()->all(),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function protectionDeviceContext(Device $device): array
    {
        $detail = $this->protectionDevices->detail($device->id, 5, 5) ?? [];
        $protection = is_array($detail['protection'] ?? null) ? $detail['protection'] : [];
        $status = (string) ($protection['display_status'] ?? 'unknown');

        $block = [
            'device_id' => $device->id,
            'hostname' => $device->hostname,
            'reported' => (bool) ($protection['reported'] ?? false),
            'display_status' => $status,
            'display_label' => (string) ($protection['display_label'] ?? (ProtectionStatus::DISPLAY_LABELS[$status] ?? 'Unknown')),
        ];

        if (! $block['reported']) {
            $block['note'] = 'No protection report has been received for this device. Its protection status is unknown; do not state or imply that it is protected.';

            return $block;
        }

        [$expected, $expectedReason] = $this->protectionFacts->expectedProtected($device);
        $refreeze = $this->protectionActions->applicability(ProtectionAiActions::REFREEZE, $device->id);
        $engine = is_array($protection['engine'] ?? null) ? $protection['engine'] : [];
        $overlay = is_array($protection['overlay'] ?? null) ? $protection['overlay'] : [];
        $maintenance = is_array($protection['maintenance'] ?? null) ? $protection['maintenance'] : null;
        $overlayMax = (float) ($overlay['max_size_mb'] ?? 0);

        $block += [
            'last_reported_display_status' => $protection['last_reported_display_status'] ?? null,
            'effective_state' => $protection['effective_state'] ?? null,
            'requested_mode' => $protection['requested_mode'] ?? null,
            'restart_required' => (bool) ($protection['restart_required'] ?? false),
            'thaw_restarts_remaining' => $protection['thaw_restarts_remaining'] ?? null,
            'pending_mode' => data_get($protection, 'pending.mode'),
            'protection_capable' => (bool) ($protection['protection_capable'] ?? false),
            'active_provider' => $protection['active_provider'] ?? null,
            'engine_installed' => $engine['installed'] ?? null,
            'engine_reachable' => $engine['reachable'] ?? null,
            'engine_version' => $engine['version'] ?? null,
            'native_driver' => $this->nativeDriverContext($protection['native_driver'] ?? null),
            'overlay_status' => $overlay['status'] ?? null,
            'overlay_used_percent' => $overlayMax > 0 && is_numeric($overlay['used_mb'] ?? null) ? round(((float) $overlay['used_mb']) / $overlayMax * 100, 1) : null,
            'maintenance_phase' => $maintenance['phase'] ?? null,
            'maintenance_deadline_at' => $maintenance['deadline_at'] ?? null,
            'policy_apply_status' => data_get($protection, 'desired_config.status'),
            'reported_at' => $protection['reported_at'] ?? null,
            'expected_protected' => $expected,
            'expected_reason' => $expectedReason,
            'refreeze_applicable' => $refreeze['ok'],
            'refreeze_blocked_reason' => $refreeze['ok'] ? null : $refreeze['reason'],
            'errors' => collect($protection['errors'] ?? [])
                ->filter(fn (mixed $error): bool => is_array($error))
                ->take(5)
                ->map(fn (array $error): array => [
                    'code' => (string) ($error['code'] ?? ''),
                    'severity' => (string) ($error['severity'] ?? ''),
                    'message' => $this->scrubText((string) ($error['message'] ?? ''), 160),
                ])
                ->values()
                ->all(),
            'recent_events' => collect($detail['events'] ?? [])
                ->take(5)
                ->map(fn (array $event): array => [
                    'type' => $event['type'] ?? null,
                    'severity' => $event['severity'] ?? null,
                    'occurred_at' => $event['occurred_at'] ?? null,
                    'message' => $this->scrubText((string) ($event['message'] ?? ''), 160),
                ])
                ->values()
                ->all(),
            'recent_commands' => collect($detail['commands'] ?? [])
                ->take(5)
                ->map(fn (array $command): array => [
                    'action' => $command['action'] ?? null,
                    'status' => $command['status'] ?? null,
                    'origin' => $command['origin'] ?? null,
                    'error_code' => $command['error_code'] ?? null,
                    'created_at' => $command['created_at'] ?? null,
                ])
                ->values()
                ->all(),
            'maintenance_runs' => collect($detail['maintenance_executions'] ?? [])
                ->take(3)
                ->map(fn (array $run): array => [
                    'status' => $run['status'] ?? null,
                    'outcome' => $run['outcome'] ?? null,
                    'window_start' => $run['window_start'] ?? null,
                ])
                ->values()
                ->all(),
        ];

        return $block;
    }

    /**
     * Text that originates on a device (report error messages, event messages) goes to the model as data: control
     * characters and line breaks are flattened and the length is bounded, so it cannot pose as structure or instructions.
     */
    private function scrubText(string $text, int $limit): string
    {
        $flat = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));

        return mb_substr($flat, 0, $limit);
    }

    private function mentionsProtection(string $question): bool
    {
        return preg_match('/\b(protect(?:ed|ion)?|unprotected|freez\w*|frozen|thaw\w*|reboot[- ]to[- ]restore|overlay|uwf|write[- ]filter|deep[- ]freeze)\b/i', $question) === 1;
    }

    /**
     * Removes any claim that the device in scope is protected when its protection display status is not "protected"
     * (including "unknown" for a device without protection data): such facts and inferences are dropped and an
     * explicit note replaces them in the summary. Only statements about that device are touched; statements that
     * merely mention a mode ("requested mode is frozen") are not claims of protection.
     *
     * @param  array<string,mixed>  $answer
     * @param  array<string,mixed>  $context
     * @return array<string,mixed>
     */
    private function guardProtectionClaims(array $answer, array $context): array
    {
        $device = is_array($context['device'] ?? null) ? $context['device'] : null;
        if ($device === null) {
            return $answer;
        }

        $status = (string) data_get($context, 'protection.device.display_status', 'unknown');
        if ($status === 'protected') {
            return $answer;
        }

        // Only where Workstation Protection is a topic: the module is in use (this device or the fleet has reported
        // protection data) or the operator asked about it. Elsewhere "protected" may mean something else entirely.
        $moduleInUse = (bool) data_get($context, 'protection.device.reported', false) || is_array(data_get($context, 'protection.fleet'));
        if (! $moduleInUse && ! $this->mentionsProtection((string) ($context['raw_question'] ?? $context['question'] ?? ''))) {
            return $answer;
        }

        $hostname = strtolower(trim((string) ($device['hostname'] ?? '')));
        $removed = 0;

        foreach (['known_facts', 'inferences'] as $key) {
            $answer[$key] = array_values(array_filter(
                is_array($answer[$key] ?? null) ? $answer[$key] : [],
                function (mixed $item) use ($hostname, &$removed): bool {
                    if (is_array($item) && $this->claimsDeviceProtected((string) ($item['statement'] ?? ''), $hostname)) {
                        $removed++;

                        return false;
                    }

                    return true;
                }
            ));
        }

        $kept = [];
        $summaryClaims = false;
        foreach ((array) preg_split('/(?<=[.!?])\s+/', trim((string) ($answer['reasoning_summary'] ?? ''))) as $sentence) {
            if ($this->claimsDeviceProtected((string) $sentence, $hostname)) {
                $summaryClaims = true;

                continue;
            }
            $kept[] = (string) $sentence;
        }
        if ($summaryClaims) {
            $label = (string) data_get($context, 'protection.device.display_label', 'Unknown');
            $kept[] = 'Note: the protection of '.($device['hostname'] ?? 'this device').' is not confirmed (status: '.$label.'), so it must not be treated as protected.';
            $answer['reasoning_summary'] = trim(implode(' ', array_filter($kept, fn (string $sentence): bool => trim($sentence) !== '')));
        }

        if ($removed > 0 || $summaryClaims) {
            $answer['context_gaps'][] = 'A statement presenting '.($device['hostname'] ?? 'the device').' as protected was corrected because its protection display status is "'.$status.'", not "protected".';
        }

        return $answer;
    }

    /**
     * @param  array<string,mixed>  $device  protection.device block of the context
     */
    private function protectionStatement(array $device): string
    {
        $host = (string) ($device['hostname'] ?? 'The device');
        $status = (string) ($device['display_status'] ?? 'unknown');
        $label = (string) ($device['display_label'] ?? 'Unknown');

        if ($status === 'protected') {
            return $host.' reports Workstation Protection as Protected (confirmed by the protection engine'.(! empty($device['reported_at']) ? ' at '.$device['reported_at'] : '').').';
        }

        $details = [];
        foreach (['requested_mode' => 'requested mode', 'effective_state' => 'effective state', 'overlay_status' => 'overlay'] as $key => $name) {
            if (! empty($device[$key])) {
                $details[] = $name.' '.$device[$key];
            }
        }

        return sprintf(
            'Workstation Protection status of %s is %s (display status "%s")%s; it is not confirmed protected.',
            $host,
            $label,
            $status,
            $details === [] ? '' : ', '.implode(', ', $details)
        );
    }

    /**
     * Protection actions the deterministic fallback proposes for a device in scope (the same vetted set the model has).
     *
     * @param  array<string,mixed>  $device  protection.device block of the context
     * @return list<array<string,mixed>>
     */
    private function protectionRecommendations(string $findingType, array $device, string $deviceId): array
    {
        $scope = ['type' => 'device', 'id' => $deviceId];
        $action = fn (string $type, string $why): array => [
            'action_type' => $type,
            'target_scope' => $scope,
            'arguments' => [],
            'why_this_action' => $why,
            'rollback_possible' => false,
            'approval_required' => true,
        ];

        $refresh = $action(ProtectionAiActions::REFRESH_STATUS, 'Confirm the current protection state of the device with a fresh report before anything is changed.');
        $diagnostics = $action(ProtectionAiActions::COLLECT_DIAGNOSTICS, 'Collect protection preflight checks, engine events and the engine log to find out why protection is not healthy.');

        $diagnosticFirst = in_array($findingType, ['protection_overlay_critical', 'protection_overlay_exhausted', 'protection_volume_failed', 'protection_state_not_durable', 'protection_layout_moved', 'protection_state_space_unavailable', 'protection_host_volume_low_space', 'protection_boot_configuration_tampered', 'protection_baseline_integrity_failed', 'protection_child_rotation_failed', 'protection_native_boot_not_active', 'protection_maintenance_failures'], true)
            || ($device['display_status'] ?? '') === 'error';

        $actions = $diagnosticFirst ? [$diagnostics, $refresh] : [$refresh];
        if (! $diagnosticFirst && ($findingType === 'protection_not_enforced' || ($device['display_status'] ?? '') === 'unprotected')) {
            $actions[] = $diagnostics;
        }
        if (($device['refreeze_applicable'] ?? false) === true) {
            $actions[] = $action(ProtectionAiActions::REFREEZE, 'The device is expected to be protected but reports "unprotected": set it back to frozen for its next restart (no restart is forced). It needs a plan approval and the protection module approval.');
        }

        return $actions;
    }

    private function claimsDeviceProtected(string $text, string $hostnameLower): bool
    {
        $text = trim($text);
        if ($text === '') {
            return false;
        }

        $subject = '(?:'.($hostnameLower !== '' ? preg_quote($hostnameLower, '/').'|' : '').'(?:this|the)\s+(?:device|endpoint|machine|workstation|pc|computer)|device)';
        $adverbs = '(?:(?:fully|properly|currently|now|already|still|actively|successfully|really)\s+)*';
        $claims = [
            '/\b'.$subject.'\s+(?:is|are|remains?|stays?|appears?(?:\s+to\s+be)?|seems?(?:\s+to\s+be)?)\s+'.$adverbs.'(?:protected|frozen)\b/i',
            '/\bprotection\b[^.!?]*\b(?:is|remains|appears\s+to\s+be)\s+'.$adverbs.'(?:active|enabled|in\s+force|enforced|working|effective)\b/i',
        ];
        $negation = '/\b(?:not|no|never|none|without|isn\'t|aren\'t|wasn\'t|cannot|can\'t|unknown|unconfirmed|unverified|unable)\b/i';

        // "Protected by Defender / the firewall / BitLocker" is another kind of protection, not a claim about this module.
        $otherProtection = '/\b(?:defender|antivirus|anti-virus|firewall|bitlocker|encrypt\w*|real-time|tamper|malware|virus|edr)\b/i';
        $workstationProtection = '/\b(?:freez\w*|frozen|reboot[- ]to[- ]restore|overlay|write[- ]filter|uwf|workstation\s+protection)\b/i';

        foreach ((array) preg_split('/(?<=[.!?])\s+/', $text) as $sentence) {
            $sentence = (string) $sentence;
            if (preg_match($negation, $sentence) === 1) {
                continue;
            }
            if (preg_match($otherProtection, $sentence) === 1 && preg_match($workstationProtection, $sentence) !== 1) {
                continue;
            }
            $about = preg_match('/\b'.$subject.'\b/i', $sentence) === 1;
            foreach ($claims as $index => $pattern) {
                if (preg_match($pattern, $sentence) === 1 && ($index === 0 || $about)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function deterministicFallback(array $context): array
    {
        $question = trim((string) data_get($context, 'question', data_get($context, 'raw_question', '')));
        $questionIntent = $this->inferQuestionIntent($question);
        $risk = data_get($context, 'risk.score', 0);
        $health = data_get($context, 'health.score', 100);
        $findings = collect($context['findings'] ?? []);
        $criticalFinding = $findings->firstWhere('severity', 'high') ?? $findings->first();
        $fleetCounts = is_array(data_get($context, 'fleet.counts')) ? data_get($context, 'fleet.counts') : [];
        $questionMatches = is_array(data_get($context, 'fleet.question_matches')) ? data_get($context, 'fleet.question_matches') : [];
        $topRiskyDevices = collect(data_get($context, 'fleet.top_risky_devices', []))
            ->filter(fn (mixed $row): bool => is_array($row))
            ->take(3)
            ->values();

        $openFindingsTotal = (int) ($fleetCounts['open_findings_total'] ?? 0);
        $devicesTotal = (int) ($fleetCounts['devices_total'] ?? 0);
        $devicesOnline = (int) ($fleetCounts['devices_online'] ?? 0);
        $topRiskySummary = $topRiskyDevices
            ->map(function (array $row): string {
                $hostname = trim((string) ($row['hostname'] ?? $row['device_id'] ?? 'unknown-device'));
                $score = is_numeric($row['score'] ?? null) ? round((float) $row['score'], 1) : null;
                $severity = trim((string) ($row['severity'] ?? 'unknown'));

                if ($score === null) {
                    return $hostname.' ('.$severity.')';
                }

                return $hostname.' (risk '.$score.', '.$severity.')';
            })
            ->implode(', ');

        $knownFacts = [];
        if (! empty($context['device'])) {
            $knownFacts[] = [
                'statement' => 'The device is '.$context['device']['hostname'].' running '.$context['device']['os_name'].' '.$context['device']['os_version'].'.',
                'citations' => ['device:'.($context['device']['id'] ?? 'unknown')],
            ];
        }
        if (! empty($context['group'])) {
            $knownFacts[] = [
                'statement' => 'The selected group '.$context['group']['name'].' has '.(int) data_get($context, 'group.member_count', 0).' member devices.',
                'citations' => ['group:'.(data_get($context, 'group.id') ?? 'unknown')],
            ];
        }
        if (! empty($context['package'])) {
            $knownFacts[] = [
                'statement' => 'The selected package is '.$context['package']['name'].' (slug: '.($context['package']['slug'] ?? 'n/a').').',
                'citations' => ['package:'.(data_get($context, 'package.id') ?? 'unknown')],
            ];
        }
        if ($fleetCounts !== []) {
            $knownFacts[] = [
                'statement' => 'Fleet scope currently includes '.(int) ($fleetCounts['devices_total'] ?? 0).' devices and '.(int) ($fleetCounts['open_findings_total'] ?? 0).' open findings.',
                'citations' => ['fleet:counts'],
            ];
        }
        if ($topRiskyDevices->isNotEmpty()) {
            $knownFacts[] = [
                'statement' => 'Top risky devices right now: '.$topRiskySummary.'.',
                'citations' => ['fleet:top_risky_devices'],
            ];
        }
        if (
            ! empty($questionMatches['devices'])
            || ! empty($questionMatches['groups'])
            || ! empty($questionMatches['packages'])
        ) {
            $knownFacts[] = [
                'statement' => 'The question text matched '.count($questionMatches['devices'] ?? []).' devices, '.count($questionMatches['groups'] ?? []).' groups, and '.count($questionMatches['packages'] ?? []).' packages in current inventory.',
                'citations' => ['fleet:question_matches'],
            ];
        }
        if (is_numeric($risk)) {
            $knownFacts[] = [
                'statement' => 'The current risk score is '.round((float) $risk, 2).'.',
                'citations' => ['risk:latest'],
            ];
        }
        if (is_numeric($health)) {
            $knownFacts[] = [
                'statement' => 'The current health score is '.round((float) $health, 2).'.',
                'citations' => ['health:latest'],
            ];
        }

        // Workstation Protection facts: stated exactly as stored. "Protected" appears only for display status "protected".
        $protectionDevice = is_array(data_get($context, 'protection.device')) ? data_get($context, 'protection.device') : null;
        $protectionFleet = is_array(data_get($context, 'protection.fleet')) ? data_get($context, 'protection.fleet') : null;
        $protectionQuestion = $this->mentionsProtection($question);
        if ($protectionDevice !== null && ($protectionDevice['reported'] ?? false)) {
            $knownFacts[] = [
                'statement' => $this->protectionStatement($protectionDevice),
                'citations' => ['protection:device:'.($protectionDevice['device_id'] ?? 'unknown')],
            ];
        } elseif ($protectionDevice !== null && $protectionQuestion) {
            $knownFacts[] = [
                'statement' => 'No protection report has been received from '.($protectionDevice['hostname'] ?? 'this device').'; its protection status is unknown.',
                'citations' => ['protection:device:'.($protectionDevice['device_id'] ?? 'unknown')],
            ];
        }
        if ($protectionFleet !== null && $protectionQuestion) {
            $knownFacts[] = [
                'statement' => sprintf(
                    'Workstation Protection across %d reporting devices: %d protected, %d unprotected, %d pending restart, %d in error, %d in maintenance, %d offline, %d unsupported.',
                    (int) ($protectionFleet['reported'] ?? 0),
                    (int) ($protectionFleet['protected'] ?? 0),
                    (int) ($protectionFleet['unprotected'] ?? 0),
                    (int) ($protectionFleet['pending_restart'] ?? 0),
                    (int) ($protectionFleet['error'] ?? 0),
                    (int) ($protectionFleet['maintenance'] ?? 0),
                    (int) ($protectionFleet['offline'] ?? 0),
                    (int) ($protectionFleet['unsupported'] ?? 0)
                ),
                'citations' => ['protection:fleet'],
            ];
        }

        $recommendedActions = [];
        $criticalType = (string) ($criticalFinding['type'] ?? '');
        $deviceId = data_get($context, 'device.id');
        if ($deviceId && $protectionDevice !== null && (str_starts_with($criticalType, 'protection_') || ($protectionQuestion && in_array($protectionDevice['display_status'] ?? '', ['unprotected', 'error'], true)))) {
            $recommendedActions = $this->protectionRecommendations($criticalType, $protectionDevice, (string) $deviceId);
        } elseif ($criticalFinding) {
            $targetScope = data_get($context, 'device.id')
                ? ['type' => 'device', 'id' => data_get($context, 'device.id')]
                : ['type' => 'fleet', 'id' => 'fleet'];
            $actionType = data_get($context, 'device.id')
                ? ($criticalFinding['type'] === 'defender_disabled' ? 're_enable_security_control' : 're_run_inventory')
                : 'open_approval_request';

            $recommendedActions[] = [
                'action_type' => $actionType,
                'target_scope' => $targetScope,
                'arguments' => $actionType === 're_enable_security_control'
                    ? ['control' => 'defender']
                    : ($actionType === 're_run_inventory'
                        ? ['reason' => 'refresh-telemetry']
                        : ['reason' => 'review-fleet-risk']),
                'why_this_action' => 'The recommendation is tied to the most severe active finding.',
                'rollback_possible' => false,
                'approval_required' => $criticalFinding['severity'] !== 'low',
            ];
        }

        $reasoningSummary = '';
        if ($questionIntent === 'greeting') {
            $reasoningSummary = 'Hello. Fleet snapshot: '.$openFindingsTotal.' open findings across '.$devicesTotal.' devices ('.$devicesOnline.' online).';
            if ($topRiskySummary !== '') {
                $reasoningSummary .= ' Highest risk devices: '.$topRiskySummary.'.';
            }
        } elseif (empty($context['device']) && $questionIntent === 'fleet_size') {
            $reasoningSummary = 'The fleet has '.$devicesTotal.' devices, '.$devicesOnline.' of them online.';
        } elseif (empty($context['device']) && in_array($questionIntent, ['fleet_status', 'risk_today', 'general'], true)) {
            if ($openFindingsTotal > 0 || $topRiskySummary !== '') {
                $reasoningSummary = 'Today, there are '.$openFindingsTotal.' open findings across '.$devicesTotal.' devices ('.$devicesOnline.' online).';
                if ($topRiskySummary !== '') {
                    $reasoningSummary .= ' Highest risk devices right now: '.$topRiskySummary.'.';
                }
            } else {
                $reasoningSummary = 'Today, I do not see active open findings in the current fleet snapshot.';
            }
        } else {
            $reasoningSummary = $findings->isEmpty()
                ? (
                    empty($context['device'])
                        ? 'No active high-confidence threat is grounded for a specific device in this request. Ask for fleet risks, or mention a device, group, or package for targeted analysis.'
                        : 'Current telemetry does not show an active high-confidence threat on '.(string) data_get($context, 'device.hostname', 'this device').'. Continue monitoring and refresh telemetry if this device is under investigation.'
                )
                : 'Current telemetry indicates elevated risk'.(
                    data_get($context, 'device.hostname')
                        ? ' on '.data_get($context, 'device.hostname')
                        : ' across the fleet'
                ).' driven by active findings that should be reviewed before broader action.';
        }

        $riskLevel = ((float) $risk) >= 80 ? 'critical' : (((float) $risk) >= 60 ? 'high' : (((float) $risk) >= 30 ? 'medium' : 'low'));
        if (empty($context['device']) && $topRiskyDevices->isNotEmpty()) {
            $fleetRiskLevel = collect($topRiskyDevices)->contains(fn (array $row): bool => strtolower((string) ($row['severity'] ?? '')) === 'critical')
                ? 'critical'
                : (collect($topRiskyDevices)->contains(fn (array $row): bool => strtolower((string) ($row['severity'] ?? '')) === 'high')
                    ? 'high'
                    : (collect($topRiskyDevices)->contains(fn (array $row): bool => strtolower((string) ($row['severity'] ?? '')) === 'medium')
                        ? 'medium'
                        : 'low'));
            $riskLevel = $fleetRiskLevel;
        }

        return [
            'reasoning_summary' => $reasoningSummary,
            'known_facts' => $knownFacts,
            'inferences' => $findings->isEmpty()
                ? ($openFindingsTotal > 0 ? [[
                    'statement' => 'The fleet likely needs operator triage because open findings remain unresolved.',
                    'confidence' => 0.66,
                    'citations' => ['fleet:counts'],
                ]] : [])
                : [[
                    'statement' => data_get($context, 'device.hostname')
                        ? 'The device likely needs operator review because at least one active finding is present.'
                        : 'The fleet likely needs operator review because active findings are present.',
                    'confidence' => 0.72,
                    'citations' => ['finding:'.($criticalFinding['id'] ?? 'latest')],
                ]],
            'confidence_score' => $findings->isEmpty() ? 0.62 : 0.76,
            'risk_level' => $riskLevel,
            'recommended_actions' => $recommendedActions,
            'why_this_action' => $recommendedActions === [] ? 'No safe automated action was justified from current context.' : 'The action is targeted at the most severe active issue visible in current telemetry.',
            'rollback_possible' => false,
            'approval_required' => $recommendedActions !== [],
            'requires_human_review' => true,
            'context_gaps' => [],
            'citations' => array_values(array_unique(array_merge(
                data_get($context, 'device.id') ? ['device:'.data_get($context, 'device.id')] : ['fleet:counts'],
                $topRiskyDevices->isNotEmpty() ? ['fleet:top_risky_devices'] : [],
                $findings->map(fn (array $finding) => 'finding:'.$finding['id'])->all()
            ))),
        ];
    }

    private function inferQuestionIntent(string $question): string
    {
        $normalized = mb_strtolower(trim($question));
        if ($normalized === '') {
            return 'general';
        }

        if (in_array($normalized, ['hi', 'hello', 'hey', 'good morning', 'good afternoon', 'merhaba', 'selam'], true)) {
            return 'greeting';
        }

        // "How many devices are in the fleet?" asks for the size of the fleet, not for findings.
        if (
            preg_match('/\b(?:how many|number of|count of)\b.*\b(?:devices?|computers?|pcs?|endpoints?|machines?)\b/', $normalized) === 1
            || str_contains($normalized, 'fleet size')
            || preg_match('/(?:kaç|kac)\s+(?:cihaz|bilgisayar)|cihaz sayısı|bilgisayar sayısı/u', $normalized) === 1
        ) {
            return 'fleet_size';
        }

        if (
            str_contains($normalized, 'today')
            || str_contains($normalized, 'bugün')
            || str_contains($normalized, 'what is bad')
            || str_contains($normalized, "what's bad")
            || str_contains($normalized, 'what is wrong')
            || str_contains($normalized, "what's wrong")
        ) {
            return 'risk_today';
        }

        if (
            str_contains($normalized, 'status')
            || str_contains($normalized, 'going on')
            || str_contains($normalized, 'issue')
            || str_contains($normalized, 'problem')
            || str_contains($normalized, 'risk')
            || str_contains($normalized, 'durum')
            || str_contains($normalized, 'sorun')
        ) {
            return 'fleet_status';
        }

        return 'general';
    }
}
