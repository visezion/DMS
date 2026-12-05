<?php

namespace Tests\Feature\Automation;

use App\Ai\LlmGateway;
use App\Ai\ModelLicenceAdvisor;
use App\Domain\Assistant\OpenAiChatClient;
use App\Domain\Autonomy\AutonomousAiAdvisor;
use App\Integrations\ConnectorRegistry;
use App\Integrations\Connectors\OpenAiCompatibleConnector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Support\LlmEndpoint;
use App\Integrations\Support\LlmException;
use App\Models\ConnectorInstance;
use App\Services\Integrations\ConnectorManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LlmConnectorTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'http://127.0.0.1:11434/v1';
    private const KEY = 'sk-test-SECRETKEY0123456789';

    private function context(array $config = [], array $secrets = []): ConnectorContext
    {
        return new ConnectorContext('i1', null, $config + ['base_url' => self::BASE, 'model' => 'qwen2.5:7b-instruct', 'json_mode' => true], $secrets);
    }

    private function provider(string $model = 'qwen2.5:7b-instruct', array $secrets = []): ConnectorInstance
    {
        $manager = app(ConnectorManager::class);
        $instance = $manager->create('llm_openai_compatible', 'Local model', ['base_url' => self::BASE, 'model' => $model, 'json_mode' => true] + $secrets);

        return $manager->setEnabled($instance, true);
    }

    /** A fresh fake each time: Http::fake() calls stack, and the first matching stub wins. */
    private function fakeHttp(array $stubs): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake($stubs);
    }

    private function answer(string $text, array $usage = ['prompt_tokens' => 11, 'completion_tokens' => 5, 'total_tokens' => 16]): array
    {
        return ['model' => 'qwen2.5:7b-instruct', 'choices' => [['message' => ['content' => $text]]], 'usage' => $usage];
    }

    public function test_the_connector_is_discovered_with_the_llm_capability(): void
    {
        $manifest = app(ConnectorRegistry::class)->manifest('llm_openai_compatible');
        $this->assertTrue($manifest->can('llm_provider'));
        $this->assertSame('ai', $manifest->category);
        $this->assertSame(['api_key'], $manifest->secretFields());
    }

    public function test_chat_posts_an_openai_compatible_request_and_reads_text_and_tokens(): void
    {
        $this->fakeHttp([self::BASE.'/chat/completions' => Http::response($this->answer('Hello there'))]);
        $out = (new OpenAiCompatibleConnector())->chat($this->context([], ['api_key' => self::KEY]), [['role' => 'user', 'content' => 'hi']], ['json' => true, 'max_tokens' => 50]);

        $this->assertSame('Hello there', $out->text);
        $this->assertSame(16, $out->totalTokens);
        $this->assertSame(11, $out->promptTokens);
        Http::assertSent(function ($request) {
            return $request->url() === self::BASE.'/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer '.self::KEY)
                && $request['model'] === 'qwen2.5:7b-instruct' && $request['max_tokens'] === 50
                && $request['response_format'] === ['type' => 'json_object'] && $request['messages'][0]['content'] === 'hi';
        });
    }

    public function test_no_key_means_no_authorization_header(): void
    {
        $this->fakeHttp([self::BASE.'/chat/completions' => Http::response($this->answer('ok'))]);
        (new OpenAiCompatibleConnector())->chat($this->context(), [['role' => 'user', 'content' => 'hi']]);
        Http::assertSent(fn ($r) => ! $r->hasHeader('Authorization'));
    }

    public function test_failures_become_llm_exceptions_that_never_contain_the_key(): void
    {
        $this->fakeHttp([self::BASE.'/chat/completions' => fn () => throw new ConnectionException('cURL error while sending '.self::KEY)]);
        try {
            (new OpenAiCompatibleConnector())->chat($this->context([], ['api_key' => self::KEY]), [['role' => 'user', 'content' => 'hi']]);
            $this->fail('no exception');
        } catch (LlmException $e) {
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
            $this->assertStringContainsString('could not be reached', $e->getMessage());
        }

        $this->fakeHttp([self::BASE.'/chat/completions' => Http::response(['error' => 'nope'], 500)]);
        $this->expectException(LlmException::class);
        (new OpenAiCompatibleConnector())->chat($this->context(), [['role' => 'user', 'content' => 'hi']]);
    }

    public function test_an_empty_answer_is_an_error(): void
    {
        $this->fakeHttp([self::BASE.'/chat/completions' => Http::response(['choices' => [['message' => ['content' => '  ']]]])]);
        $this->expectException(LlmException::class);
        (new OpenAiCompatibleConnector())->chat($this->context(), [['role' => 'user', 'content' => 'hi']]);
    }

    public function test_health_checks_the_server_and_that_it_offers_the_model(): void
    {
        $connector = new OpenAiCompatibleConnector();
        $this->fakeHttp([self::BASE.'/models' => Http::response(['data' => [['id' => 'qwen2.5:7b-instruct'], ['id' => 'phi4']]])]);
        $this->assertTrue($connector->health($this->context())->ok);

        $missing = $connector->health($this->context(['model' => 'llama3.1:8b']));
        $this->assertFalse($missing->ok);
        $this->assertStringContainsString('does not offer the model', (string) $missing->message);

        $this->fakeHttp([self::BASE.'/models' => Http::response([], 401)]);
        $this->assertStringContainsString('refused the API key', (string) $connector->health($this->context())->message);

        $this->fakeHttp([self::BASE.'/models' => Http::response([], 404)]);
        $this->assertTrue($connector->health($this->context())->ok, 'a server without a model list is still reachable');

        $this->fakeHttp([self::BASE.'/models' => fn () => throw new ConnectionException('refused')]);
        $this->assertFalse($connector->health($this->context())->ok);
    }

    public function test_the_test_button_asks_the_model_a_harmless_question(): void
    {
        $this->fakeHttp([self::BASE.'/chat/completions' => Http::response($this->answer('OK'))]);
        $outcome = (new OpenAiCompatibleConnector())->test($this->context());
        $this->assertTrue($outcome->ok);
        $this->assertStringContainsString('OK', (string) $outcome->message);
    }

    public function test_local_and_private_servers_are_allowed_but_metadata_and_credentials_are_not(): void
    {
        foreach (['http://localhost:11434/v1', 'http://127.0.0.1:8080/v1', 'http://192.168.1.20:8000/v1', 'https://api.openai.com/v1'] as $url) {
            LlmEndpoint::useResolver(fn () => ['93.184.216.34']);
            try {
                $this->assertSame($url, LlmEndpoint::vet($url));
            } finally {
                LlmEndpoint::useResolver(null);
            }
        }
        foreach (['http://169.254.169.254/latest', 'http://[fe80::1]/v1', 'http://0.0.0.0/v1', 'file:///etc/passwd', 'ftp://x/v1', 'http://user:pw@127.0.0.1/v1', 'not a url'] as $bad) {
            try {
                LlmEndpoint::vet($bad);
                $this->fail("{$bad} was accepted");
            } catch (\InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }

        $this->fakeHttp([]);
        $this->assertFalse((new OpenAiCompatibleConnector())->health($this->context(['base_url' => 'http://169.254.169.254/v1']))->ok);
        Http::assertNothingSent();
    }

    public function test_model_licence_guidance_follows_the_verified_table(): void
    {
        $expect = [
            'phi4' => 'green', 'phi3:mini' => 'green', 'qwen2.5:7b-instruct' => 'green', 'qwen2.5:14b' => 'green', 'qwen2.5-7b-instruct-q4_k_m' => 'green', 'mistral:7b-instruct' => 'green',
            'qwen2.5:3b' => 'red', 'qwen2.5-3b-instruct' => 'red', 'ministral-8b' => 'red',
            'llama3.1:8b' => 'amber', 'gemma2:9b' => 'amber', 'qwen2.5:72b' => 'amber',
            'my-private-model' => 'unknown', 'gpt-4o-mini' => 'unknown', '' => 'unknown',
        ];
        foreach ($expect as $name => $level) {
            $this->assertSame($level, ModelLicenceAdvisor::classify($name)['level'], $name);
        }
        $this->assertStringContainsString('Research', ModelLicenceAdvisor::classify('qwen2.5:3b')['licence']);
        $this->assertStringContainsString('Built with Llama', ModelLicenceAdvisor::classify('llama3.3')['note']);
    }

    public function test_without_a_provider_the_gateway_reports_rule_based_mode(): void
    {
        Config::set('services.openai.api_key', null);
        $gateway = app(LlmGateway::class);
        $this->assertFalse($gateway->hasProvider());
        $this->assertSame('Rule-based mode', $gateway->status()['label']);
        $this->assertSame('rule_based', $gateway->status()['mode']);
        $this->expectException(LlmException::class);
        $gateway->chat([['role' => 'user', 'content' => 'x']]);
    }

    public function test_an_enabled_instance_becomes_the_provider_and_a_disabled_or_paused_one_does_not(): void
    {
        Config::set('services.openai.api_key', null);
        $instance = $this->provider('qwen2.5:3b');
        $gateway = app(LlmGateway::class);

        $status = $gateway->status();
        $this->assertSame('model', $status['mode']);
        $this->assertSame('red', $status['licence']['level']);
        $this->assertTrue($gateway->hasProvider());

        $instance->forceFill(['circuit_open_until' => now()->addMinutes(5)])->save();
        $this->assertFalse($gateway->hasProvider(), 'a paused provider is skipped');
        $instance->forceFill(['circuit_open_until' => null, 'enabled' => false])->save();
        $this->assertFalse($gateway->hasProvider());
    }

    public function test_the_gateway_calls_the_connector_and_parses_json_answers(): void
    {
        $this->provider();
        $this->fakeHttp([self::BASE.'/chat/completions' => Http::response($this->answer("Sure:\n```json\n{\"a\": 1}\n```"))]);
        $out = app(LlmGateway::class)->json([['role' => 'user', 'content' => 'x']]);
        $this->assertSame(['a' => 1], $out['payload']);
        $this->assertSame(16, $out['response']->totalTokens);

        $this->fakeHttp([self::BASE.'/chat/completions' => Http::response($this->answer('not json at all'))]);
        $this->expectException(LlmException::class);
        app(LlmGateway::class)->json([['role' => 'user', 'content' => 'x']]);
    }

    public function test_openai_chat_client_uses_the_connector_and_keeps_its_old_answer_shape(): void
    {
        Config::set('services.openai.api_key', null);
        $client = new OpenAiChatClient();
        $this->assertFalse($client->isConfigured());

        $this->provider();
        $this->fakeHttp([self::BASE.'/chat/completions' => Http::response($this->answer('{"reasoning_summary":"fine"}'))]);
        $this->assertTrue($client->isConfigured());
        $result = $client->generateJson([['role' => 'user', 'content' => 'hello']]);

        $this->assertSame('fine', $result['payload']['reasoning_summary']);
        $this->assertSame(16, $result['token_usage']['total_tokens']);
        $this->assertSame('qwen2.5:7b-instruct', $result['model']);
        Http::assertSent(fn ($r) => str_starts_with($r->url(), self::BASE) && ! str_contains($r->url(), 'api.openai.com'));
    }

    public function test_openai_itself_is_just_one_provider_configuration(): void
    {
        $manager = app(ConnectorManager::class);
        $instance = $manager->create('llm_openai_compatible', 'OpenAI', ['base_url' => 'https://api.openai.com/v1', 'model' => 'gpt-4o-mini', 'api_key' => self::KEY]);
        $manager->setEnabled($instance, true);
        $this->assertSame('model', app(LlmGateway::class)->status()['mode']);
        $this->assertSame('unknown', app(LlmGateway::class)->status()['licence']['level']);
    }

    public function test_the_autonomy_advisor_may_pick_among_local_candidates_only_and_a_different_pick_is_never_auto_executable(): void
    {
        $candidates = [
            ['summary' => 'Restart service', 'decision_score' => 90, 'confidence_score' => 80, 'eligible_for_auto_execute' => true],
            ['summary' => 'Isolate device', 'decision_score' => 70, 'confidence_score' => 60, 'eligible_for_auto_execute' => true],
        ];
        Config::set('autonomous_response.ai.driver', 'llm');

        // No provider: local ranking.
        $local = (new AutonomousAiAdvisor())->rank([], $candidates);
        $this->assertSame('Restart service', $local['recommended_action']['summary']);
        $this->assertTrue($local['eligible_for_auto_execute']);

        $this->provider();
        $this->fakeHttp([self::BASE.'/chat/completions' => Http::response($this->answer('{"best_index": 1, "rationale": "isolating is safer"}'))]);
        $picked = (new AutonomousAiAdvisor())->rank([], $candidates);
        $this->assertSame('Isolate device', $picked['recommended_action']['summary']);
        $this->assertFalse($picked['eligible_for_auto_execute'], 'a model pick that differs from the local top is advisory only');
        $this->assertSame('llm', $picked['explanation']['driver']);

        $this->fakeHttp([self::BASE.'/chat/completions' => Http::response($this->answer('{"best_index": 9, "rationale": "invented"}'))]);
        $this->assertSame('Restart service', (new AutonomousAiAdvisor())->rank([], $candidates)['recommended_action']['summary'], 'an invalid pick falls back to the local ranking');
    }
}
