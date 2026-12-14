<?php

namespace Tests\Feature\Packages;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Services\Packages\WingetFailure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** A failed winget install names its exit code, and the codes that retrying does not fix are not retried (field report: Chrome, 0x8A150011). */
class WingetFailureResultTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.endpoint_intelligence.device_request_auth_mode' => 'compat']);
    }

    private function makeRun(string $jobType = 'install_package'): JobRun
    {
        $device = Device::query()->create([
            'id' => (string) Str::uuid(), 'hostname' => 'WINGET-01', 'os_name' => 'Windows', 'os_version' => '10.0.26100',
            'status' => 'online', 'last_seen_at' => now(), 'agent_version' => '1.10.0',
        ]);
        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(), 'job_type' => $jobType, 'status' => 'queued', 'priority' => 100,
            'payload' => ['winget_id' => 'Google.Chrome', 'scope' => 'machine'], 'target_type' => 'device', 'target_id' => $device->id,
        ]);

        return JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'acked']);
    }

    private function postFailure(JobRun $run, int $exitCode, array $result = [])
    {
        return $this->postJson('/api/v1/device/job-result', [
            'job_run_id' => $run->id,
            'device_id' => $run->device_id,
            'status' => 'failed',
            'exit_code' => $exitCode,
            'result_payload' => $result + ['StdOut' => 'Installer hash does not match; this cannot be overridden when running as admin', 'winget_path' => 'C:\\Program Files\\WindowsApps\\winget.exe'],
            'idempotency_key' => $run->id.':1700000001:failed:'.$exitCode,
        ]);
    }

    public function test_hash_mismatch_is_explained_and_not_retried(): void
    {
        $run = $this->makeRun();

        $this->postFailure($run, -1978335215)->assertOk()->assertJson(['retry_scheduled' => false]);

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertNull($run->next_retry_at);
        $this->assertStringContainsString('0x8A150011', (string) $run->last_error);
        $this->assertStringContainsString('does not match the SHA-256', (string) $run->last_error);
    }

    public function test_unknown_winget_id_is_not_retried(): void
    {
        $run = $this->makeRun();
        $this->postFailure($run, -1978335212)->assertOk()->assertJson(['retry_scheduled' => false]);
        $this->assertStringContainsString('0x8A150014', (string) $run->refresh()->last_error);
    }

    public function test_other_winget_codes_are_named_and_still_retried(): void
    {
        $run = $this->makeRun();
        $this->postFailure($run, 0x8A150050 - 0x100000000)->assertOk()->assertJson(['retry_scheduled' => true]);
        $this->assertStringContainsString('winget failed with 0x8A150050', (string) $run->refresh()->last_error);
    }

    public function test_a_failed_msi_is_explained_and_still_retried(): void
    {
        $run = $this->makeRun();
        $this->postFailure($run, -1978335159, ['StdOut' => "Successfully verified installer hash\r\nStarting package install...\r\nInstaller failed with exit code: 1603"])
            ->assertOk()->assertJson(['retry_scheduled' => true]);
        $error = (string) $run->refresh()->last_error;
        $this->assertStringContainsString('0x8A150049', $error);
        $this->assertStringContainsString('installer (an MSI) failed', $error);
        $this->assertStringContainsString('1603', $error);
    }

    public function test_an_error_the_agent_sent_is_kept(): void
    {
        $run = $this->makeRun();
        $this->postFailure($run, -1978335215, ['error' => 'agent says why'])->assertOk();
        $this->assertSame('agent says why', $run->refresh()->last_error);
    }

    public function test_only_winget_jobs_and_winget_codes(): void
    {
        $this->assertNull(WingetFailure::describe('run_script', -1978335215, null));
        $this->assertNull(WingetFailure::describe('install_msi', -1978335215, null));
        $this->assertNull(WingetFailure::describe('install_package', 1603, null));
        $this->assertNull(WingetFailure::describe('install_package', -1978335215, ['winget_path' => null]), 'an MSI run of a package is not winget');
        $this->assertTrue(WingetFailure::describe('uninstall_package', -1978335215, null)['permanent']);
    }
}

