<?php

namespace Tests\Feature\Api;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class UwfResultHonestyTest extends TestCase
{
    use RefreshDatabase;

    private function submit(string $message, string $status): array
    {
        $device = Device::query()->create([
            'id' => (string) Str::uuid(),
            'hostname' => 'UWF-HONEST-01',
            'os_name' => 'Windows',
            'os_version' => '10.0.19045',
            'status' => 'online',
            'last_seen_at' => now(),
            'agent_version' => '2.0.2',
        ]);
        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => 'apply_policy',
            'status' => 'queued',
            'priority' => 100,
            'payload' => ['rules' => [['type' => 'uwf', 'config' => []]]],
            'target_type' => 'device',
            'target_id' => $device->id,
        ]);
        $run = JobRun::query()->create([
            'id' => (string) Str::uuid(),
            'job_id' => $job->id,
            'device_id' => $device->id,
            'status' => 'pending',
        ]);

        $this->postJson('/api/v1/device/job-result', [
            'job_run_id' => $run->id,
            'device_id' => $device->id,
            'status' => $status,
            'exit_code' => 2,
            'result_payload' => [
                'compliance_status' => 'non_compliant',
                'rules' => [['type' => 'uwf', 'compliant' => false, 'message' => $message]],
            ],
        ])->assertStatus(200);

        return [$run->fresh(), $job->fresh()];
    }

    public function test_unsupported_edition_uwf_result_is_not_rewritten_to_compliant(): void
    {
        [$run] = $this->submit('UWF not supported on this Windows edition (edition=Windows 10 Pro)', 'non_compliant');

        $this->assertNotSame('success', $run->status);
        $payload = $run->result_payload ?? [];
        $this->assertSame('non_compliant', $payload['compliance_status'] ?? null);
        $this->assertFalse($payload['rules'][0]['compliant']);
        $this->assertTrue($payload['uwf_unsupported_edition'] ?? false);
        $this->assertStringContainsString('not supported on this Windows edition', $payload['rules'][0]['reason']);
        $this->assertArrayNotHasKey('uwf_skipped_unsupported_platform', $payload);
    }

    public function test_reboot_in_progress_uwf_result_keeps_true_status(): void
    {
        [$run] = $this->submit('reboot queued', 'non_compliant');

        $payload = $run->result_payload ?? [];
        $this->assertNotSame('success', $run->status);
        $this->assertFalse($payload['rules'][0]['compliant']);
        $this->assertArrayNotHasKey('uwf_reboot_in_progress', $payload);
    }
}
