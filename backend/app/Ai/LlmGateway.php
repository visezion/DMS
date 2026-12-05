<?php

namespace App\Ai;

use App\Integrations\ConnectorRegistry;
use App\Integrations\Contracts\LlmProvider;
use App\Integrations\Contracts\LlmResponse;
use App\Integrations\Support\LlmException;
use App\Models\ConnectorInstance;
use App\Services\Integrations\ConnectorManager;
use Throwable;

/**
 * The one door to a language model. Everything that wants AI (assistant, autonomy advisor, summaries, explanations, drafts) asks
 * the gateway, which uses the enabled "llm_provider" connector instance of the current organisation (or a platform-level one).
 *
 * Without a provider hasProvider() is false and callers fall back to their rule-based behaviour: DMS never requires an AI.
 */
class LlmGateway
{
    public const CAPABILITY = 'llm_provider';

    public function __construct(private readonly ConnectorRegistry $registry, private readonly ConnectorManager $manager)
    {
    }

    public function instance(): ?ConnectorInstance
    {
        try {
            $ids = array_keys(array_filter($this->registry->manifests(), fn ($m) => $m->can(self::CAPABILITY)));
            if ($ids === []) {
                return null;
            }
            $candidates = ConnectorInstance::query()->whereIn('connector', $ids)->where('enabled', true)
                ->orderByRaw('case when tenant_id is null then 1 else 0 end')->orderBy('created_at')->get();
            foreach ($candidates as $instance) {
                if (! $instance->circuitOpen() && $this->manager->isConfigured($instance)) {
                    return $instance;
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        return null;
    }

    public function hasProvider(): bool
    {
        return $this->instance() !== null;
    }

    /**
     * @param  list<array{role:string,content:string}>  $messages
     * @param  array{json?:bool,max_tokens?:int,temperature?:float}  $options
     *
     * @throws LlmException
     */
    public function chat(array $messages, array $options = []): LlmResponse
    {
        $instance = $this->instance();
        if ($instance === null) {
            throw new LlmException('No AI model is configured.');
        }
        $provider = $this->registry->make($instance->connector);
        if (! $provider instanceof LlmProvider) {
            throw new LlmException('The configured connector cannot answer prompts.');
        }
        try {
            return $provider->chat($this->manager->context($instance), $messages, $options);
        } catch (LlmException $e) {
            throw new LlmException($this->manager->scrub($instance, $e->getMessage()));
        }
    }

    /**
     * Chat and parse a JSON object out of the answer.
     *
     * @param  list<array{role:string,content:string}>  $messages
     * @return array{payload:array<string,mixed>,response:LlmResponse}
     *
     * @throws LlmException
     */
    public function json(array $messages, array $options = []): array
    {
        $response = $this->chat($messages, ['json' => true] + $options);
        $payload = self::decodeJson($response->text);
        if ($payload === null) {
            throw new LlmException('The model did not answer with valid JSON.');
        }

        return ['payload' => $payload, 'response' => $response];
    }

    /** @return array{mode:string,label:string,provider:?string,model:?string,instance_id:?string,licence:?array<string,string>} */
    public function status(): array
    {
        $instance = $this->instance();
        if ($instance === null) {
            $legacy = trim((string) config('services.openai.api_key')) !== '';

            return [
                'mode' => $legacy ? 'legacy_openai' : 'rule_based',
                'label' => $legacy ? 'OpenAI (server setting)' : 'Rule-based mode',
                'provider' => $legacy ? 'OpenAI (OPENAI_API_KEY in the server settings; add it as an AI model connector instead)' : null,
                'model' => $legacy ? (string) config('services.openai.model') : null,
                'instance_id' => null,
                'licence' => $legacy ? ModelLicenceAdvisor::classify((string) config('services.openai.model')) : null,
            ];
        }
        $model = (string) ($instance->config['model'] ?? '');

        return ['mode' => 'model', 'label' => 'AI model: '.$model, 'provider' => $instance->name, 'model' => $model, 'instance_id' => $instance->id, 'licence' => ModelLicenceAdvisor::classify($model)];
    }

    /** @return array<string,mixed>|null */
    public static function decodeJson(string $content): ?array
    {
        $decoded = json_decode($content, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/is', $content, $m) === 1 && is_array($decoded = json_decode($m[1], true))) {
            return $decoded;
        }
        $start = strpos($content, '{');
        $end = strrpos($content, '}');
        if ($start !== false && $end !== false && $end > $start && is_array($decoded = json_decode(substr($content, $start, $end - $start + 1), true))) {
            return $decoded;
        }

        return null;
    }
}
