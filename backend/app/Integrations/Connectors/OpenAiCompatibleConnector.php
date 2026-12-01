<?php

namespace App\Integrations\Connectors;

use App\Integrations\Contracts\Connector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Contracts\Health;
use App\Integrations\Contracts\LlmProvider;
use App\Integrations\Contracts\LlmResponse;
use App\Integrations\Contracts\Manifest;
use App\Integrations\Contracts\Outcome;
use App\Integrations\Support\LlmEndpoint;
use App\Integrations\Support\LlmException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * AI model through any OpenAI-compatible chat API: Ollama (http://localhost:11434/v1), llama.cpp server, vLLM, LM Studio, or a hosted
 * service such as OpenAI itself (base URL https://api.openai.com/v1 plus a key). OpenAI is just one configuration of this connector.
 *
 * DMS ships no model weights. The connector only speaks HTTP to the server the administrator names.
 */
final class OpenAiCompatibleConnector implements Connector, LlmProvider
{
    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'llm_openai_compatible',
            name: 'AI model (OpenAI-compatible API)',
            description: 'Optional. Lets DMS ask a language model to summarise, explain and draft. Works with a local server (Ollama, llama.cpp, vLLM) or any OpenAI-compatible service. The model only proposes; people decide. Without it DMS runs in Rule-based mode.',
            category: 'ai',
            capabilities: ['llm_provider'],
            schema: [
                'type' => 'object',
                'required' => ['base_url', 'model'],
                'additionalProperties' => false,
                'properties' => [
                    'base_url' => ['type' => 'string', 'title' => 'Base URL', 'maxLength' => 500, 'x-placeholder' => 'http://localhost:11434/v1', 'x-help' => 'The address up to and including /v1. Ollama: http://localhost:11434/v1. llama.cpp server: http://localhost:8080/v1. OpenAI: https://api.openai.com/v1.', 'x-order' => 1],
                    'model' => ['type' => 'string', 'title' => 'Model name', 'maxLength' => 120, 'x-placeholder' => 'qwen2.5:7b-instruct', 'x-help' => 'The exact model name your server uses. A licence notice is shown for names DMS recognises. DMS does not download or ship models.', 'x-order' => 2],
                    'api_key' => ['type' => 'string', 'title' => 'API key (optional)', 'x-secret' => true, 'maxLength' => 300, 'x-help' => 'Leave empty for a local server without a key.', 'x-order' => 3],
                    'timeout_seconds' => ['type' => 'integer', 'title' => 'Timeout (seconds)', 'minimum' => 3, 'maximum' => 300, 'default' => 30, 'x-order' => 4],
                    'max_output_tokens' => ['type' => 'integer', 'title' => 'Longest answer (tokens)', 'minimum' => 64, 'maximum' => 4000, 'default' => 700, 'x-order' => 5],
                    'json_mode' => ['type' => 'boolean', 'title' => 'Ask the server for JSON answers', 'default' => false, 'x-help' => 'Turn on only if your server supports response_format json_object (OpenAI, vLLM and recent Ollama do).', 'x-order' => 6],
                ],
            ],
        );
    }

    public function health(ConnectorContext $context): Health
    {
        try {
            $base = LlmEndpoint::vet((string) $context->config('base_url'));
        } catch (InvalidArgumentException $e) {
            return Health::failed($e->getMessage());
        }
        $started = microtime(true);
        try {
            $response = $this->request($context)->timeout(min(10, $this->timeout($context)))->get($base.'/models');
        } catch (Throwable $e) {
            return Health::failed('The model server did not answer: '.$this->clean($context, $e->getMessage()));
        }
        $ms = (int) round((microtime(true) - $started) * 1000);
        if ($response->status() === 401 || $response->status() === 403) {
            return Health::failed('The server refused the API key (HTTP '.$response->status().').');
        }
        if (! $response->successful()) {
            // Some servers have no model list; reachability is still useful, so a 404 on /models is not a failure.
            return $response->status() === 404 ? Health::ok('Server reachable (it does not list models).', $ms) : Health::failed('The server answered HTTP '.$response->status().'.');
        }
        $ids = collect((array) $response->json('data', []))->pluck('id')->filter()->map(fn ($v) => (string) $v)->all();
        $model = (string) $context->config('model');
        if ($ids !== [] && ! in_array($model, $ids, true) && ! in_array($model.':latest', $ids, true)) {
            return Health::failed("The server is reachable but does not offer the model \"{$model}\". Available: ".implode(', ', array_slice($ids, 0, 8)).'.');
        }

        return Health::ok('Server reachable and the model is available.', $ms);
    }

    public function test(ConnectorContext $context): Outcome
    {
        try {
            $answer = $this->chat($context, [['role' => 'user', 'content' => 'Reply with the single word OK.']], ['max_tokens' => 16]);
        } catch (LlmException $e) {
            return Outcome::failed($e->getMessage(), false);
        }

        return Outcome::delivered('The model answered: '.mb_substr(trim($answer->text), 0, 80));
    }

    public function chat(ConnectorContext $context, array $messages, array $options = []): LlmResponse
    {
        try {
            $base = LlmEndpoint::vet((string) $context->config('base_url'));
        } catch (InvalidArgumentException $e) {
            throw new LlmException($e->getMessage());
        }
        $model = trim((string) $context->config('model'));
        $payload = [
            'model' => $model,
            'messages' => array_values($messages),
            'temperature' => (float) ($options['temperature'] ?? 0.2),
            'max_tokens' => (int) ($options['max_tokens'] ?? $context->config('max_output_tokens', config('automation.ai.max_output_tokens', 700))),
        ];
        if (! empty($options['json']) && (bool) $context->config('json_mode', false)) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        try {
            $response = $this->request($context)->timeout($this->timeout($context))->post($base.'/chat/completions', $payload);
        } catch (Throwable $e) {
            throw new LlmException('The model server could not be reached: '.$this->clean($context, $e->getMessage()));
        }
        if (! $response->successful()) {
            throw new LlmException('The model server answered HTTP '.$response->status().'.');
        }
        $content = $response->json('choices.0.message.content');
        if (is_array($content)) {
            $content = implode("\n", array_map(fn ($p) => is_array($p) ? (string) ($p['text'] ?? '') : (string) $p, $content));
        }
        if (! is_string($content) || trim($content) === '') {
            throw new LlmException('The model answered with an empty message.');
        }
        $usage = (array) $response->json('usage', []);

        return new LlmResponse(
            trim($content), (string) ($response->json('model') ?? $model),
            isset($usage['prompt_tokens']) ? (int) $usage['prompt_tokens'] : null,
            isset($usage['completion_tokens']) ? (int) $usage['completion_tokens'] : null,
            isset($usage['total_tokens']) ? (int) $usage['total_tokens'] : null,
        );
    }

    private function request(ConnectorContext $context): \Illuminate\Http\Client\PendingRequest
    {
        $request = Http::withHeaders(['User-Agent' => 'DMS-LLM/1', 'Accept' => 'application/json'])
            ->withOptions(['allow_redirects' => false])
            ->connectTimeout(5);
        $key = (string) $context->secret('api_key', '');

        return $key !== '' ? $request->withToken($key) : $request;
    }

    private function timeout(ConnectorContext $context): int
    {
        return max(3, min(300, (int) $context->config('timeout_seconds', config('automation.ai.default_timeout_seconds', 30))));
    }

    private function clean(ConnectorContext $context, string $message): string
    {
        $key = (string) $context->secret('api_key', '');
        if ($key !== '') {
            $message = str_replace($key, '[hidden]', $message);
        }

        return mb_substr($message, 0, 300);
    }
}
