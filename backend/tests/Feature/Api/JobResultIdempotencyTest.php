<?php

namespace Tests\Feature\Api;

use App\Models\ComplianceResult;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobEvent;
use App\Models\JobRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class JobResultIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // These tests post unsigned device requests; do not depend on the ambient auth mode.
        config(['services.endpoint_intelligence.device_request_auth_mode' => 'compat']);
    }

    private function makeRun(string $jobType = 'run_script', array $payload = ['script' => 'echo hi']): array
    {
        $device = Device::query()->create([
            'id' => (string) Str::uuid(),
            'hostname' => 'IDEMPOTENCY-01',
            'os_name' => 'Windows',
            'os_version' => '10.0.19045',
            'status' => 'online',
            'last_seen_at' => now(),
            'agent_version' => '2.0.2',
        ]);
        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => $jobType,
            'status' => 'queued',
            'priority' => 100,
            'payload' => $payload,
            'target_type' => 'device',
            'target_id' => $device->id,
        ]);
        $run = JobRun::query()->create([
            'id' => (string) Str::uuid(),
            'job_id' => $job->id,
            'device_id' => $device->id,
            'status' => 'acked',
        ]);

        return [$device, $job, $run];
    }

    private function postResult(JobRun $run, array $overrides = [])
    {
        return $this->postJson('/api/v1/device/job-result', array_merge([
            'job_run_id' => $run->id,
            'device_id' => $run->device_id,
            'status' => 'success',
            'exit_code' => 0,
            'result_payload' => ['stdout' => 'ok'],
            'idempotency_key' => $run->id.':1700000001:success:0',
        ], $overrides));
    }

    public function test_duplicate_result_for_same_idempotency_key_is_applied_once(): void
    {
        [, $job, $run] = $this->makeRun();

        $this->postResult($run)->assertStatus(200)->assertJsonMissing(['duplicate' => true]);
        $this->postResult($run)->assertStatus(200)->assertJson(['ok' => true, 'duplicate' => true]);
        $this->postResult($run)->assertStatus(200)->assertJson(['ok' => true, 'duplicate' => true]);

        $run->refresh();
        $this->assertSame('success', $run->status);
        $this->assertSame(1, (int) $run->attempt_count);
        $this->assertSame(1, JobEvent::query()->where('job_run_id', $run->id)->where('event_type', 'completed')->count());
        $this->assertSame('success', DmsJob::query()->find($job->id)->status);
    }

    public function test_duplicate_failed_result_does_not_burn_retry_attempts(): void
    {
        [, , $run] = $this->makeRun();
        $key = $run->id.':1700000001:failed:1';

        $first = $this->postResult($run, ['status' => 'failed', 'exit_code' => 1, 'result_payload' => ['error' => 'boom'], 'idempotency_key' => $key]);
        $first->assertStatus(200)->assertJson(['retry_scheduled' => true]);

        $second = $this->postResult($run, ['status' => 'failed', 'exit_code' => 1, 'result_payload' => ['error' => 'boom'], 'idempotency_key' => $key]);
        $second->assertStatus(200)->assertJson(['duplicate' => true]);

        $run->refresh();
        $this->assertSame(1, (int) $run->attempt_count);
        $this->assertSame('pending', $run->status);
    }

    public function test_duplicate_policy_result_creates_one_compliance_result(): void
    {
        [$device, , $run] = $this->makeRun('apply_policy', ['rules' => [], 'policy_version_id' => (string) Str::uuid()]);
        $body = ['result_payload' => ['compliance_status' => 'compliant', 'rules' => []]];

        $this->postResult($run, $body)->assertStatus(200);
        $this->postResult($run, $body)->assertStatus(200)->assertJson(['duplicate' => true]);

        $this->assertSame(1, ComplianceResult::query()->where('device_id', $device->id)->count());
    }

    public function test_different_idempotency_keys_are_both_applied(): void
    {
        [, , $run] = $this->makeRun();

        $this->postResult($run, ['status' => 'failed', 'exit_code' => 1, 'result_payload' => ['error' => 'a'], 'idempotency_key' => $run->id.':1:failed:1'])->assertStatus(200);
        $this->postResult($run, ['status' => 'success', 'idempotency_key' => $run->id.':2:success:0'])
            ->assertStatus(200)->assertJsonMissing(['duplicate' => true]);

        $this->assertSame(2, JobEvent::query()->where('job_run_id', $run->id)->where('event_type', 'completed')->count());
        $this->assertSame('success', $run->refresh()->status);
    }

    public function test_results_without_idempotency_key_keep_legacy_behaviour(): void
    {
        [, , $run] = $this->makeRun();

        $this->postResult($run, ['idempotency_key' => null])->assertStatus(200)->assertJsonMissing(['duplicate' => true]);
        $this->postResult($run, ['idempotency_key' => null])->assertStatus(200)->assertJsonMissing(['duplicate' => true]);

        $this->assertSame(2, JobEvent::query()->where('job_run_id', $run->id)->where('event_type', 'completed')->count());
    }

    public function test_every_dispatched_command_carries_a_payload_hash_matching_the_agent_candidate(): void
    {
        $payload = [
            'zeta' => "Merhaba D\u{00fc}nya \u{015f}\u{011f} & a+b <x> 'q' c:/tmp/x",
            'args' => [],
            'alpha' => ['k' => [1, 2.5, true, null], 'e' => (object) []],
            'cmd' => 'say "hi"',
        ];
        [$device, $job, $run] = $this->makeRun('run_script', $payload);
        $run->update(['status' => 'pending']);

        $response = $this->postJson('/api/v1/device/checkin', ['device_id' => $device->id])->assertStatus(200);
        $commands = $response->json('commands');
        $this->assertCount(1, $commands);

        $hash = $commands[0]['envelope']['payload_sha256'] ?? '';
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        // Same constant is asserted by the agent test PayloadHashEnforcementTests, so both sides stay in lock-step.
        $this->assertSame('a1b27fe744399436f1a0eaa2e276f0e9b4f8e0b13087e5695b0a3c3f369ce424', $hash);
    }
}
