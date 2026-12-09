<?php

namespace Tests\Feature\Printing;

use App\Domain\Remediation\ProtectionJobGuard;
use App\Models\Printing\PrintDeviceState;
use App\Models\Printing\PrintDeviceSync;
use App\Services\Printing\PrintSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The agent's job result reaches the ingestor, a failed print_sync is never retried by the check-in chain, and the job type is reserved. */
class PrintCheckinHookTest extends TestCase
{
    use PrintingSyncFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.endpoint_intelligence.device_request_auth_mode' => 'compat']);
    }

    private function postResult($run, string $status, array $result)
    {
        return $this->postJson('/api/v1/device/job-result', [
            'job_run_id' => $run->id, 'device_id' => $run->device_id, 'status' => $status, 'exit_code' => $status === 'success' ? 0 : 1,
            'result_payload' => $result, 'idempotency_key' => $run->id.':1700000001:'.$status.':0',
        ]);
    }

    public function test_a_success_result_fills_the_printer_states(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $printer = $this->ippPrinter('Lab', 'lab');
        $this->assign($printer, 'device', $device->id);
        $job = app(PrintSyncService::class)->queueFor($device);
        $run = $this->runOf($job);
        $run->update(['status' => 'acked']);

        $this->postResult($run, 'success', ['desired_hash' => $job->payload['desired_hash'], 'printers' => [['key' => $printer->id, 'name' => 'Lab', 'status' => 'installed', 'message' => '']]])->assertOk();

        $this->assertSame('installed', PrintDeviceState::query()->where('device_id', $device->id)->first()->status);
        $this->assertSame('applied', PrintDeviceSync::query()->where('device_id', $device->id)->first()->status);
    }

    public function test_a_failed_print_sync_is_not_retried_automatically(): void
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $this->assign($this->ippPrinter('Lab', 'lab'), 'device', $device->id);
        $job = app(PrintSyncService::class)->queueFor($device);
        $run = $this->runOf($job);
        $run->update(['status' => 'acked']);

        $this->postResult($run, 'failed', ['error_code' => 'invalid_payload'])->assertOk()->assertJson(['retry_scheduled' => false]);

        $this->assertSame('failed', PrintDeviceSync::query()->where('device_id', $device->id)->first()->status);
    }

    public function test_the_job_type_is_closed_to_ai_and_the_generic_job_endpoint(): void
    {
        $this->assertSame('print_person_only', ProtectionJobGuard::violation('print_sync', [])['code']);
        $user = $this->makeUser(['jobs.write', 'jobs.read', 'devices.write']);
        $device = $this->makeDevice();

        $response = $this->postJson('/api/v1/admin/jobs', ['job_type' => 'print_sync', 'payload' => ['schema' => 1], 'target_type' => 'device', 'target_id' => $device->id], $this->bearer($user));

        $response->assertStatus(403);
        $this->assertSame('print_job_type_reserved', $response->json('code'));
    }
}
