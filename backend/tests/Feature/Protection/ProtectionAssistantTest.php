<?php

namespace Tests\Feature\Protection;

use App\Domain\Assistant\AssistantService;
use App\Domain\Assistant\OpenAiChatClient;
use App\Models\Device;
use App\Models\ThreatFinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\Support\CreatesProtectionAiFixtures;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/**
 * The assistant's read-only protection context, and the rules it must keep: never claim a device is protected unless
 * its display status is "protected", recommend only the vetted protection actions. No network is ever used: the
 * OpenAI client is mocked, and stray HTTP requests fail the test.
 */
class ProtectionAssistantTest extends TestCase
{
    use CreatesProtectionAiFixtures;
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    /**
     * @param  array<string,mixed>  $answer  what the "model" returns
     * @param  array<int,array{role:string,content:string}>|null  $captured  the messages sent to the model
     */
    private function assistantAnswering(array $answer, ?array &$captured = null): AssistantService
    {
        $this->mock(OpenAiChatClient::class, function (MockInterface $mock) use ($answer, &$captured): void {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('generateJson')->andReturnUsing(function (array $messages) use ($answer, &$captured): array {
                $captured = $messages;

                return ['payload' => $answer, 'token_usage' => ['total_tokens' => 1], 'model' => 'mock-model'];
            });
        });

        return app(AssistantService::class);
    }

    private function offlineAssistant(): AssistantService
    {
        config()->set('services.openai.api_key', '');

        return app(AssistantService::class);
    }

    /**
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    private function modelAnswer(array $overrides = []): array
    {
        return array_merge([
            'reasoning_summary' => 'LAB-GUARD-01 has 1 protection question to review.',
            'known_facts' => [['statement' => 'The requested mode is frozen.', 'citations' => ['protection:device']]],
            'inferences' => [],
            'confidence_score' => 0.8,
            'risk_level' => 'medium',
            'recommended_actions' => [],
            'why_this_action' => 'Review the device.',
            'rollback_possible' => false,
            'approval_required' => false,
            'requires_human_review' => true,
            'context_gaps' => [],
            'citations' => ['device:lab-guard-01'],
        ], $overrides);
    }

    /**
     * @param  array<int,array{role:string,content:string}>  $messages
     * @return array<string,mixed>
     */
    private function sentContext(array $messages): array
    {
        $prefix = 'Authoritative context JSON: ';
        foreach ($messages as $message) {
            if (str_starts_with((string) $message['content'], $prefix)) {
                return json_decode(substr((string) $message['content'], strlen($prefix)), true, 512, JSON_THROW_ON_ERROR);
            }
        }

        $this->fail('The model was not sent a context message.');
    }

    private function guardedDevice(): Device
    {
        return $this->makeDevice(['hostname' => 'LAB-GUARD-01']);
    }

    // ------------------------------------------------------------------------------------------------
    // Context
    // ------------------------------------------------------------------------------------------------

    public function test_the_model_receives_the_fleet_summary_and_the_protection_state_of_the_device_in_scope(): void
    {
        $device = $this->guardedDevice();
        $this->makeUnprotectedState($device, 600, ['recovery_key_id' => 'key-abc', 'recovery_secret_encrypted' => 'SECRET-XYZ-ENCRYPTED']);
        $other = $this->makeDevice(['hostname' => 'LAB-OK-02']);
        $this->makeProtectionState($other);

        $captured = null;
        $result = $this->assistantAnswering($this->modelAnswer(), $captured)->ask([
            'question' => 'Why is LAB-GUARD-01 not protected?',
            'device_id' => $device->id,
            'mode' => 'explain',
        ]);

        $context = $this->sentContext($captured);
        $protection = $context['protection'];

        $this->assertStringContainsString('display_status is exactly "protected"', $protection['rule']);
        $this->assertSame(2, $protection['fleet']['reported']);
        $this->assertSame(1, $protection['fleet']['protected']);
        $this->assertSame(1, $protection['fleet']['unprotected']);
        $this->assertSame(2, $protection['fleet']['total_enrolled']);
        $this->assertSame(['LAB-GUARD-01'], array_column($protection['attention_devices'], 'hostname'));

        $block = $protection['device'];
        $this->assertTrue($block['reported']);
        $this->assertSame('unprotected', $block['display_status']);
        $this->assertSame('Unprotected', $block['display_label']);
        $this->assertSame('frozen', $block['requested_mode']);
        $this->assertSame('unprotected', $block['effective_state']);
        $this->assertTrue($block['expected_protected']);
        $this->assertSame('requested_mode_frozen', $block['expected_reason']);
        $this->assertTrue($block['refreeze_applicable']);
        $this->assertSame('normal', $block['overlay_status']);
        $this->assertSame(7.3, $block['overlay_used_percent']);
        $this->assertSame(['display_status_changed'], array_column($block['recent_events'], 'type'));

        // Secrets never reach the model, whatever the state row holds.
        $json = json_encode($context);
        $this->assertStringNotContainsString('SECRET-XYZ-ENCRYPTED', $json);
        $this->assertStringNotContainsString('key-abc', $json);
        $this->assertStringNotContainsString('recovery_secret', $json);

        // The model is told the rules.
        $system = implode("\n", array_column(array_filter($captured, fn ($m) => $m['role'] === 'system'), 'content'));
        $this->assertStringContainsString('Protection policy:', $system);
        $this->assertStringContainsString('protection_refreeze', $system);
        $this->assertArrayHasKey('answer', $result);
        Http::assertNothingSent();
    }

    public function test_a_device_without_protection_data_is_described_as_unknown_and_gets_no_protection_claim(): void
    {
        $device = $this->guardedDevice();
        $reporting = $this->makeDevice(['hostname' => 'LAB-OK-02']);
        $this->makeProtectionState($reporting);

        $captured = null;
        $result = $this->assistantAnswering($this->modelAnswer([
            'reasoning_summary' => 'LAB-GUARD-01 is protected and has 0 open findings. Review the 3 other devices.',
            'known_facts' => [
                ['statement' => 'LAB-GUARD-01 is fully protected.', 'citations' => ['device:1']],
                ['statement' => 'The requested mode is frozen.', 'citations' => ['device:1']],
            ],
            'inferences' => [['statement' => 'LAB-GUARD-01 appears to be protected.', 'confidence' => 0.7, 'citations' => ['device:1']]],
        ]), $captured)->ask(['question' => 'Is LAB-GUARD-01 protected?', 'device_id' => $device->id]);

        $block = $this->sentContext($captured)['protection']['device'];
        $this->assertFalse($block['reported']);
        $this->assertSame('unknown', $block['display_status']);
        $this->assertStringContainsString('unknown', $block['note']);
        $this->assertArrayNotHasKey('refreeze_applicable', $block, 'nothing to judge without a report');

        $answer = $result['answer'];
        $statements = array_column($answer['known_facts'], 'statement');
        $this->assertNotContains('LAB-GUARD-01 is fully protected.', $statements);
        $this->assertContains('The requested mode is frozen.', $statements, 'a mode is not a claim of protection');
        $this->assertSame([], $answer['inferences']);
        $this->assertStringNotContainsString('is protected', $answer['reasoning_summary']);
        $this->assertStringContainsString('not confirmed', $answer['reasoning_summary']);
        $this->assertStringContainsString('Review the 3 other devices.', $answer['reasoning_summary']);
        $this->assertTrue(collect($answer['context_gaps'])->contains(fn ($gap) => str_contains($gap, 'was corrected')));
    }

    public function test_the_fleet_summary_is_left_out_when_no_device_has_reported_protection_data(): void
    {
        $this->makeDevice(['hostname' => 'PLAIN-PC-01']);

        $captured = null;
        $this->assistantAnswering($this->modelAnswer(['reasoning_summary' => 'There are 1 devices.']), $captured)
            ->ask(['question' => 'How is the fleet?']);

        $context = $this->sentContext($captured);
        $this->assertArrayNotHasKey('protection', $context, 'no protection data anywhere and no device in scope: nothing to add');
        $system = implode("\n", array_column(array_filter($captured, fn ($m) => $m['role'] === 'system'), 'content'));
        $this->assertStringContainsString('Protection policy:', $system, 'the rules always apply, whatever data exists');
    }

    public function test_a_confirmed_protected_device_keeps_its_protected_claims(): void
    {
        $device = $this->guardedDevice();
        $this->makeProtectionState($device);

        $result = $this->assistantAnswering($this->modelAnswer([
            'reasoning_summary' => 'LAB-GUARD-01 is protected and reports 0 errors.',
            'known_facts' => [['statement' => 'LAB-GUARD-01 is protected.', 'citations' => ['protection:device']]],
        ]))->ask(['question' => 'Is LAB-GUARD-01 protected?', 'device_id' => $device->id]);

        $this->assertSame('LAB-GUARD-01 is protected and reports 0 errors.', $result['answer']['reasoning_summary']);
        $this->assertSame(['LAB-GUARD-01 is protected.'], array_column($result['answer']['known_facts'], 'statement'));
        $this->assertFalse(collect($result['answer']['context_gaps'])->contains(fn ($gap) => str_contains($gap, 'was corrected')));
    }

    public function test_an_offline_or_pending_device_is_not_presented_as_protected(): void
    {
        $offline = $this->makeDevice(['hostname' => 'LAB-GUARD-01', 'last_seen_at' => now()->subHours(2)]);
        $this->makeProtectionState($offline); // last report said protected, but the device has been silent for hours

        $captured = null;
        $result = $this->assistantAnswering($this->modelAnswer([
            'reasoning_summary' => 'The device is protected. LAB-GUARD-01 has 2 pending items.',
        ]), $captured)->ask(['question' => 'Check LAB-GUARD-01 protection', 'device_id' => $offline->id]);

        $block = $this->sentContext($captured)['protection']['device'];
        $this->assertSame('offline', $block['display_status']);
        $this->assertSame('protected', $block['last_reported_display_status']);
        $this->assertStringNotContainsString('The device is protected.', $result['answer']['reasoning_summary']);
        $this->assertStringContainsString('Offline', $result['answer']['reasoning_summary']);
    }

    public function test_negated_and_unprotected_statements_are_not_treated_as_claims(): void
    {
        $device = $this->guardedDevice();
        $this->makeUnprotectedState($device, 600);

        $result = $this->assistantAnswering($this->modelAnswer([
            'reasoning_summary' => 'LAB-GUARD-01 is not protected. It is unknown whether protection is active; there are 2 findings.',
            'known_facts' => [
                ['statement' => 'LAB-GUARD-01 is unprotected.', 'citations' => ['protection:device']],
                ['statement' => 'Protection is not active on LAB-GUARD-01.', 'citations' => ['protection:device']],
            ],
        ]))->ask(['question' => 'Check LAB-GUARD-01', 'device_id' => $device->id]);

        $this->assertSame('LAB-GUARD-01 is not protected. It is unknown whether protection is active; there are 2 findings.', $result['answer']['reasoning_summary']);
        $this->assertCount(2, $result['answer']['known_facts']);
        $this->assertFalse(collect($result['answer']['context_gaps'])->contains(fn ($gap) => str_contains($gap, 'was corrected')));
    }

    public function test_statements_about_other_kinds_of_protection_are_left_alone(): void
    {
        $device = $this->guardedDevice();
        $this->makeUnprotectedState($device, 600);

        $result = $this->assistantAnswering($this->modelAnswer([
            'reasoning_summary' => 'LAB-GUARD-01 is protected by Microsoft Defender and the firewall is on. There are 2 findings.',
            'known_facts' => [['statement' => 'The device is protected by BitLocker disk encryption.', 'citations' => ['device:1']]],
        ]))->ask(['question' => 'Check LAB-GUARD-01', 'device_id' => $device->id]);

        $this->assertSame('LAB-GUARD-01 is protected by Microsoft Defender and the firewall is on. There are 2 findings.', $result['answer']['reasoning_summary']);
        $this->assertSame(['The device is protected by BitLocker disk encryption.'], array_column($result['answer']['known_facts'], 'statement'));
    }

    public function test_where_the_module_is_not_in_use_the_guard_only_applies_to_questions_about_protection(): void
    {
        $device = $this->guardedDevice();
        $claim = fn (string $question): array => $this->assistantAnswering($this->modelAnswer([
            'reasoning_summary' => 'LAB-GUARD-01 is protected and has 0 findings.',
        ]))->ask(['question' => $question, 'device_id' => $device->id]);

        // No protection data anywhere and a question about something else: "protected" may mean anything, nothing is rewritten.
        $this->assertSame('LAB-GUARD-01 is protected and has 0 findings.', $claim('Summarise LAB-GUARD-01')['answer']['reasoning_summary']);

        // Asked about protection with nothing to back it up: the claim is withdrawn.
        $answer = $claim('Is LAB-GUARD-01 protected by the freeze?')['answer'];
        $this->assertStringNotContainsString('is protected and', $answer['reasoning_summary']);
        $this->assertStringContainsString('not confirmed', $answer['reasoning_summary']);
    }

    // ------------------------------------------------------------------------------------------------
    // Recommendations
    // ------------------------------------------------------------------------------------------------

    public function test_only_the_vetted_protection_actions_survive_and_their_parameters_are_fixed(): void
    {
        $device = $this->guardedDevice();
        $this->makeUnprotectedState($device, 600);
        $groupId = (string) Str::uuid();

        $result = $this->assistantAnswering($this->modelAnswer([
            'recommended_actions' => [
                [
                    'action_type' => 'protection_refreeze',
                    'target_scope' => ['type' => 'group', 'id' => $groupId],
                    'arguments' => ['mode' => 'thawed', 'restart' => ['when' => 'now'], 'restarts' => 50],
                    'why_this_action' => 'Freeze it again.',
                    'rollback_possible' => true,
                    'approval_required' => false,
                ],
                ['action_type' => 'thaw_device', 'target_scope' => ['type' => 'device', 'id' => $device->id], 'arguments' => [], 'why_this_action' => 'x', 'rollback_possible' => false, 'approval_required' => false],
                ['action_type' => 'restart_device', 'target_scope' => ['type' => 'device', 'id' => $device->id], 'arguments' => ['when' => 'now'], 'why_this_action' => 'x', 'rollback_possible' => false, 'approval_required' => false],
                ['action_type' => 'wake_on_lan', 'target_scope' => ['type' => 'device', 'id' => $device->id], 'arguments' => [], 'why_this_action' => 'x', 'rollback_possible' => false, 'approval_required' => false],
                ['action_type' => 'protection_maintenance', 'target_scope' => ['type' => 'device', 'id' => $device->id], 'arguments' => [], 'why_this_action' => 'x', 'rollback_possible' => false, 'approval_required' => false],
                ['action_type' => 'refresh_protection_status', 'target_scope' => [], 'arguments' => ['anything' => true], 'why_this_action' => 'Check.', 'rollback_possible' => false, 'approval_required' => false],
            ],
        ]))->ask(['question' => 'What should we do about LAB-GUARD-01?', 'device_id' => $device->id, 'mode' => 'recommend']);

        $actions = collect($result['answer']['recommended_actions'])->keyBy('action_type');
        $this->assertSame(['protection_refreeze', 'protection_refresh_status'], $actions->keys()->all());

        $refreeze = $actions['protection_refreeze'];
        $this->assertSame(['type' => 'device', 'id' => $device->id], $refreeze['target_scope'], 'one device, never a group');
        $this->assertSame([], $refreeze['arguments'], 'the parameters are fixed server-side, not taken from the model');
        $this->assertTrue($refreeze['approval_required']);
        $this->assertFalse($refreeze['rollback_possible']);

        $refresh = $actions['protection_refresh_status'];
        $this->assertSame(['type' => 'device', 'id' => $device->id], $refresh['target_scope']);
        $this->assertSame([], $refresh['arguments']);
        $this->assertTrue($refresh['approval_required']);

        $this->assertTrue($result['answer']['approval_required']);
        $this->assertTrue(collect($result['answer']['context_gaps'])->contains(fn ($gap) => str_contains($gap, '4 OpenAI-suggested action(s) were dropped')));
    }

    public function test_a_refreeze_is_not_recommended_where_it_does_not_apply(): void
    {
        $protected = $this->makeDevice(['hostname' => 'LAB-GUARD-01']);
        $this->makeProtectionState($protected);
        $thawedOnPurpose = $this->makeDevice(['hostname' => 'DEV-PC-03']);
        $this->makeUnprotectedState($thawedOnPurpose, 600, ['requested_mode' => 'thawed']);

        $refreeze = fn (string $deviceId): array => $this->modelAnswer(['recommended_actions' => [[
            'action_type' => 'protection_refreeze',
            'target_scope' => ['type' => 'device', 'id' => $deviceId],
            'arguments' => [],
            'why_this_action' => 'Freeze.',
            'rollback_possible' => false,
            'approval_required' => true,
        ]]]);

        $first = $this->assistantAnswering($refreeze($protected->id))->ask(['question' => 'Fix LAB-GUARD-01', 'device_id' => $protected->id]);
        $this->assertSame([], $first['answer']['recommended_actions']);
        $this->assertTrue(collect($first['answer']['context_gaps'])->contains(fn ($gap) => str_contains($gap, 'protection_refreeze was not recommended') && str_contains($gap, 'protected')));

        $second = $this->assistantAnswering($refreeze($thawedOnPurpose->id))->ask(['question' => 'Fix DEV-PC-03', 'device_id' => $thawedOnPurpose->id]);
        $this->assertSame([], $second['answer']['recommended_actions']);
        $this->assertTrue(collect($second['answer']['context_gaps'])->contains(fn ($gap) => str_contains($gap, 'Protection is not expected')));
    }

    public function test_a_protection_action_without_a_device_is_dropped(): void
    {
        $result = $this->assistantAnswering($this->modelAnswer(['recommended_actions' => [[
            'action_type' => 'protection_refresh_status',
            'target_scope' => ['type' => 'fleet', 'id' => 'fleet'],
            'arguments' => [],
            'why_this_action' => 'Check everything.',
            'rollback_possible' => false,
            'approval_required' => false,
        ]]]))->ask(['question' => 'Check the whole fleet']);

        $this->assertSame([], $result['answer']['recommended_actions']);
        $this->assertTrue(collect($result['answer']['context_gaps'])->contains(fn ($gap) => str_contains($gap, 'needs exactly one device in scope')));
    }

    // ------------------------------------------------------------------------------------------------
    // Deterministic fallback (no model)
    // ------------------------------------------------------------------------------------------------

    public function test_the_fallback_states_the_status_without_claiming_protection_and_proposes_the_vetted_actions(): void
    {
        $device = $this->guardedDevice();
        $this->makeUnprotectedState($device, 600);

        $result = $this->offlineAssistant()->ask(['question' => 'Is LAB-GUARD-01 protected?', 'device_id' => $device->id]);

        $facts = implode("\n", array_column($result['answer']['known_facts'], 'statement'));
        $this->assertStringContainsString('Workstation Protection status of LAB-GUARD-01 is Unprotected', $facts);
        $this->assertStringContainsString('it is not confirmed protected', $facts);
        $this->assertStringNotContainsString('as Protected', $facts);

        $actions = collect($result['answer']['recommended_actions']);
        $this->assertSame(['protection_refresh_status', 'protection_collect_diagnostics', 'protection_refreeze'], $actions->pluck('action_type')->all());
        $this->assertTrue($actions->every(fn ($action) => $action['approval_required'] === true && $action['target_scope'] === ['type' => 'device', 'id' => $device->id] && $action['arguments'] === []));
        Http::assertNothingSent();
    }

    public function test_the_fallback_says_unknown_for_a_device_without_data_and_proposes_nothing(): void
    {
        $device = $this->guardedDevice();

        $result = $this->offlineAssistant()->ask(['question' => 'Is LAB-GUARD-01 protected?', 'device_id' => $device->id]);

        $facts = implode("\n", array_column($result['answer']['known_facts'], 'statement'));
        $this->assertStringContainsString('No protection report has been received from LAB-GUARD-01; its protection status is unknown.', $facts);
        $this->assertStringNotContainsString('as Protected', $facts);
        $this->assertSame([], $result['answer']['recommended_actions']);

        // A question that is not about protection adds nothing about it.
        $other = $this->offlineAssistant()->ask(['question' => 'Check LAB-GUARD-01 health', 'device_id' => $device->id]);
        $this->assertStringNotContainsString('rotection', implode("\n", array_column($other['answer']['known_facts'], 'statement')));
    }

    public function test_the_fallback_reports_protected_only_for_a_confirmed_protected_device(): void
    {
        $device = $this->guardedDevice();
        $this->makeProtectionState($device);

        $result = $this->offlineAssistant()->ask(['question' => 'Is LAB-GUARD-01 protected?', 'device_id' => $device->id]);

        $facts = implode("\n", array_column($result['answer']['known_facts'], 'statement'));
        $this->assertStringContainsString('LAB-GUARD-01 reports Workstation Protection as Protected (confirmed by the protection engine', $facts);
        $this->assertSame([], $result['answer']['recommended_actions']);
    }

    public function test_a_protection_finding_leads_the_fallback_to_the_matching_protection_action(): void
    {
        $device = $this->guardedDevice();
        $this->makeProtectionState($device, ['overlay_status' => 'critical']);
        ThreatFinding::query()->create([
            'id' => (string) Str::uuid(),
            'device_id' => $device->id,
            'finding_type' => 'protection_overlay_critical',
            'severity' => 'medium',
            'confidence' => 0.9,
            'status' => 'open',
            'fingerprint' => 'protection_overlay_critical',
            'evidence' => ['summary' => 'The protection overlay is critically full.'],
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $result = $this->offlineAssistant()->ask(['question' => 'What is wrong with LAB-GUARD-01?', 'device_id' => $device->id]);

        $types = collect($result['answer']['recommended_actions'])->pluck('action_type')->all();
        $this->assertSame(['protection_collect_diagnostics', 'protection_refresh_status'], $types);
    }
}
