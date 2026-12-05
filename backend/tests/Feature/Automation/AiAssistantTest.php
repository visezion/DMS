<?php

namespace Tests\Feature\Automation;

use App\Ai\AiAssistant;
use App\Ai\PromptScrubber;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\Automation\AutomationRun;
use App\Models\Automation\AutomationWorkflow;
use App\Models\DeviceSecurityEvent;
use App\Models\Helpdesk\TicketComment;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEvent;
use App\Models\User;
use App\Services\Automation\AutomationException;
use App\Services\Automation\WorkflowService;
use App\Services\Helpdesk\TicketService;
use App\Services\Integrations\ConnectorManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class AiAssistantTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private const BASE = 'http://127.0.0.1:11434/v1';
    private const SECRETS = ['hunter2-pass', 'AbCdEf0123456789AbCdEf0123456789AbCdEf01', 'sk-live-ABCDEFGHIJKLMNOP', '123456-234567-345678-456789-567890-678901-789012-890123', 'alice@example.org', 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.abcdefghijk'];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('services.openai.api_key', null);
        $this->user = $this->makeUser(['ai.use', 'automation.edit']);
    }

    private function connectModel(string $reply = 'A short summary.'): void
    {
        $manager = app(ConnectorManager::class);
        $manager->setEnabled($manager->create('llm_openai_compatible', 'Local', ['base_url' => self::BASE, 'model' => 'qwen2.5:7b-instruct']), true);
        $this->fakeModel($reply);
    }

    private function fakeModel(string $reply, int $total = 321): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([self::BASE.'/chat/completions' => Http::response(['model' => 'qwen2.5:7b-instruct', 'choices' => [['message' => ['content' => $reply]]], 'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 21, 'total_tokens' => $total]])]);
    }

    private function sentBody(): string
    {
        $recorded = Http::recorded();
        $this->assertNotEmpty($recorded, 'the model was not called');

        return json_encode($recorded[0][0]->data());
    }

    private function noisyDevice(): \App\Models\Device
    {
        $device = $this->makeDevice(['hostname' => 'LAB-SECRET-PC']);
        foreach (self::SECRETS as $i => $secret) {
            ProtectionEvent::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'type' => 'engine_error', 'severity' => 'warning', 'message' => "failed with password={$secret} token: {$secret} and note {$secret}", 'occurred_at' => now()->subMinutes($i)]);
        }
        DeviceSecurityEvent::query()->create(['device_id' => $device->id, 'kind' => 'checkin_missed', 'severity' => 'warning', 'detail' => 'Authorization: Bearer '.self::SECRETS[2], 'fingerprint' => Str::random(20), 'occurred_at' => now()]);

        return $device;
    }

    // ---- secret scrubbing --------------------------------------------------------------------------------------------

    public function test_the_scrubber_removes_secret_shapes_and_secret_named_fields(): void
    {
        $text = 'user alice@example.org logged in with password=hunter2-pass; Authorization: Bearer abcdefgh12345678; key '.self::SECRETS[1]
            ."\n-----BEGIN PRIVATE KEY-----\nMIIEvQIBADANBgkqhkiG9w0BAQEFAASC\n-----END PRIVATE KEY----- recovery 123456-234567-345678-456789-567890-678901-789012-890123 ok";
        $clean = PromptScrubber::text($text, 2000);
        foreach (['alice@example.org', 'hunter2-pass', 'abcdefgh12345678', self::SECRETS[1], 'MIIEvQ', '123456-234567'] as $secret) {
            $this->assertStringNotContainsString($secret, $clean, $secret);
        }
        $this->assertStringContainsString('logged in', $clean, 'ordinary words survive');

        $arr = PromptScrubber::scrub(['hostname' => 'PC1', 'laps_password' => 'x1', 'nested' => ['api_key' => 'k', 'recovery_key' => 'r', 'note' => 'fine'], 'snmp_community' => 'public']);
        $this->assertSame('PC1', $arr['hostname']);
        $this->assertSame('fine', $arr['nested']['note']);
        foreach (['laps_password', 'snmp_community'] as $k) {
            $this->assertSame(PromptScrubber::MASK, $arr[$k]);
        }
        $this->assertSame(PromptScrubber::MASK, $arr['nested']['api_key']);
        $this->assertSame(PromptScrubber::MASK, $arr['nested']['recovery_key']);

        $this->assertLessThanOrEqual(63, mb_strlen(PromptScrubber::text(str_repeat('word ', 100), 60)));
    }

    public function test_the_prompt_sent_to_the_model_contains_no_secrets_and_is_size_bounded_and_audited(): void
    {
        $this->connectModel('Summary: engine errors. Next step: check the engine.');
        Config::set('automation.ai.max_prompt_chars', 1500);
        $device = $this->noisyDevice();
        for ($i = 0; $i < 60; $i++) {
            ProtectionEvent::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'type' => 'noise', 'severity' => 'info', 'message' => str_repeat('lorem ipsum ', 40), 'occurred_at' => now()->subHours($i + 1)]);
        }

        $result = app(AiAssistant::class)->summariseDevice($device, $this->user);

        $body = $this->sentBody();
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $body, 'secret reached the prompt: '.$secret);
        }
        $this->assertStringContainsString('LAB-SECRET-PC', $body);
        $this->assertLessThan(1500 + 900, strlen($body), 'prompt is bounded');
        $this->assertSame('ai', $result['mode']);
        $this->assertStringContainsString('check the engine', $result['text']);

        $audit = AuditLog::query()->where('action', 'ai.call')->firstOrFail();
        $this->assertSame($this->user->id, $audit->actor_user_id);
        $after = $audit->after;
        $this->assertSame('summarise_device', $after['feature']);
        $this->assertSame('qwen2.5:7b-instruct', $after['model']);
        $this->assertSame(321, $after['tokens']['total_tokens']);
        $this->assertContains('device_events', $after['context_categories']);
        $this->assertTrue($after['ok']);
        $this->assertStringNotContainsString('LAB-SECRET-PC', json_encode($after), 'the audit records categories, not the prompt');
    }

    public function test_a_secret_the_model_echoes_back_is_scrubbed_from_the_answer(): void
    {
        $this->connectModel('The password=hunter2-pass is in the logs and contact alice@example.org.');
        $result = app(AiAssistant::class)->summariseDevice($this->makeDevice(), $this->user);
        $this->assertStringNotContainsString('hunter2-pass', $result['text']);
        $this->assertStringNotContainsString('alice@example.org', $result['text']);
    }

    // ---- modes -------------------------------------------------------------------------------------------------------

    public function test_without_a_provider_every_helper_answers_from_rules_and_nothing_is_sent(): void
    {
        Http::fake();
        $assistant = app(AiAssistant::class);
        $device = $this->noisyDevice();

        $summary = $assistant->summariseDevice($device, $this->user);
        $this->assertSame('rule_based', $summary['mode']);
        $this->assertStringContainsString('LAB-SECRET-PC', $summary['text']);
        $this->assertStringNotContainsString('hunter2', $summary['text']);

        $ticket = app(TicketService::class)->create(['subject' => 'Printer broken', 'description' => 'It jams. password=hunter2-pass', 'requester_name' => 'Bob'], $this->user);
        $reply = $assistant->draftTicketReply($ticket, $this->user);
        $this->assertSame('rule_based', $reply['mode']);
        $this->assertStringNotContainsString('hunter2', $reply['text']);

        $draft = $assistant->suggestWorkflow('tell me when a PC is offline for 3 days', $this->user);
        $this->assertSame('rule_based', $draft['mode']);
        $this->assertSame(72, AutomationWorkflow::query()->findOrFail($draft['workflow_id'])->definition['steps'][0]['params']['hours'], '3 days became 72 hours');

        Http::assertNothingSent();
        $this->assertSame(3, AuditLog::query()->where('action', 'ai.call')->count());
        $this->assertSame(['rule_based'], AuditLog::query()->where('action', 'ai.call')->get()->pluck('after.mode')->unique()->values()->all());
    }

    public function test_a_model_that_fails_falls_back_to_rules_and_the_failure_is_audited(): void
    {
        $this->connectModel();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([self::BASE.'/chat/completions' => Http::response([], 503)]);
        $result = app(AiAssistant::class)->summariseDevice($this->makeDevice(), $this->user);
        $this->assertSame('rule_based', $result['mode']);
        $audit = AuditLog::query()->where('action', 'ai.call')->firstOrFail();
        $this->assertFalse($audit->after['ok']);
    }

    // ---- proposals only ----------------------------------------------------------------------------------------------

    public function test_a_ticket_reply_is_stored_as_an_internal_flagged_draft_that_is_never_sent(): void
    {
        $this->connectModel('Hello Bob, we are on it.');
        $ticket = app(TicketService::class)->create(['subject' => 'Printer broken', 'description' => 'It jams', 'requester_name' => 'Bob'], $this->user);
        $result = app(AiAssistant::class)->draftTicketReply($ticket, $this->user);

        $comment = TicketComment::query()->findOrFail($result['comment_id']);
        $this->assertTrue((bool) $comment->ai_draft);
        $this->assertSame('internal', $comment->visibility);
        $this->assertNull($ticket->refresh()->first_response_at, 'a draft is not a response');
    }

    public function test_a_suggested_workflow_is_always_a_draft_made_of_registry_actions_only(): void
    {
        $proposal = ['name' => 'Offline watcher', 'trigger' => ['type' => 'schedule', 'cron' => '0 8 * * *'], 'limits' => ['max_devices' => 5], 'steps' => [
            ['id' => 'find', 'action' => 'devices.find_offline', 'params' => ['hours' => 48]],
            ['id' => 'tell', 'action' => 'notify', 'params' => ['title' => 'Offline PCs']],
        ], 'pre_approved' => true, 'status' => 'published'];
        $this->connectModel(json_encode($proposal));

        $result = app(AiAssistant::class)->suggestWorkflow('Watch for PCs offline for two days', $this->user);
        $wf = AutomationWorkflow::query()->findOrFail($result['workflow_id']);

        $this->assertSame('ai', $result['mode']);
        $this->assertSame('draft', $wf->status);
        $this->assertSame('ai', $wf->origin);
        $this->assertFalse($wf->pre_approved, 'the model cannot grant itself trust');
        $this->assertStringContainsString('AI draft', $wf->name);
        $this->assertSame(0, AutomationRun::query()->count(), 'nothing ran');
    }

    public function test_an_invented_action_is_not_accepted_and_a_template_is_used_instead(): void
    {
        $this->connectModel(json_encode(['name' => 'Bad', 'trigger' => ['type' => 'manual'], 'steps' => [['id' => 's', 'action' => 'shell.run', 'params' => ['cmd' => 'format c:']]]]));
        $result = app(AiAssistant::class)->suggestWorkflow('alert on offline devices', $this->user);
        $this->assertSame('rule_based', $result['mode']);
        $this->assertStringContainsString('template was used', $result['text']);
        $steps = collect(AutomationWorkflow::query()->findOrFail($result['workflow_id'])->definition['steps'])->pluck('action')->all();
        $this->assertNotContains('shell.run', $steps);
    }

    public function test_an_ai_draft_with_a_changing_step_and_no_approval_cannot_be_published_even_by_a_person(): void
    {
        $this->connectModel(json_encode(['name' => 'Risky', 'trigger' => ['type' => 'manual'], 'targets' => ['device_ids' => []], 'steps' => [['id' => 'r', 'action' => 'protection.restart', 'params' => []]]]));
        $result = app(AiAssistant::class)->suggestWorkflow('restart everything', $this->user);
        $wf = AutomationWorkflow::query()->findOrFail($result['workflow_id']);
        $publisher = $this->makeUser(['automation.publish']);

        try {
            app(WorkflowService::class)->publish($wf, $publisher);
            $this->fail('published');
        } catch (AutomationException $e) {
            $this->assertSame('unsafe_workflow', $e->errorCode);
        }
        $this->assertSame('draft', $wf->refresh()->status);
    }

    public function test_ai_cannot_run_publish_approve_or_command_devices(): void
    {
        // Structure: the helper depends on nothing that can act.
        $deps = collect((new \ReflectionClass(AiAssistant::class))->getConstructor()->getParameters())->map(fn ($p) => (string) $p->getType())->all();
        foreach ($deps as $dep) {
            $this->assertNotContains($dep, [WorkflowService::class, \App\Services\Automation\WorkflowEngine::class, \App\Services\Protection\ProtectionCommandService::class, \App\Services\Patch\PatchRunService::class]);
        }
        $methods = collect((new \ReflectionClass(AiAssistant::class))->getMethods(\ReflectionMethod::IS_PUBLIC))->pluck('name')->all();
        foreach (['start', 'run', 'publish', 'approve', 'decide', 'cancel', 'execute'] as $verb) {
            $this->assertNotContains($verb, $methods);
        }

        // Behaviour: a whole AI session leaves no run, no approval and no device command behind.
        $this->connectModel(json_encode(['name' => 'Auto', 'trigger' => ['type' => 'manual'], 'steps' => [['id' => 'n', 'action' => 'notify', 'params' => ['title' => 'x']]]]));
        $device = $this->makeDevice();
        $assistant = app(AiAssistant::class);
        $assistant->summariseDevice($device, $this->user);
        $draft = $assistant->suggestWorkflow('notify me about things', $this->user);

        $wf = AutomationWorkflow::query()->findOrFail($draft['workflow_id']);
        $this->assertSame('draft', $wf->status);
        $this->assertSame(0, AutomationRun::query()->count());
        $this->assertSame(0, ApprovalRequest::query()->count());
        $this->assertSame(0, ProtectionCommand::query()->count());

        // A draft can be dry-run by a person but never started live; an "ai" actor cannot approve or cancel.
        $svc = app(WorkflowService::class);
        try {
            $svc->start($wf, 'manual', null);
            $this->fail('started');
        } catch (AutomationException $e) {
            $this->assertSame('not_published', $e->errorCode);
        }
        $run = $svc->start($wf, 'manual', null, [], $this->user, true);
        foreach (['decide' => fn () => $svc->decide($run, $this->user, true, null, 'ai'), 'cancel' => fn () => $svc->cancel($run, $this->user, 'ai'), 'publish' => fn () => $svc->publish($wf, $this->user, 'ai')] as $name => $call) {
            try {
                $call();
                $this->fail("{$name} was allowed for an AI actor");
            } catch (AutomationException $e) {
                $this->assertSame('human_required', $e->errorCode, $name);
            }
        }
    }
}
