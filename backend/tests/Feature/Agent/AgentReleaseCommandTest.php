<?php

namespace Tests\Feature\Agent;

use App\Models\AgentRelease;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AgentReleaseCommandTest extends TestCase
{
    use RefreshDatabase;

    private function release(string $sha256): AgentRelease
    {
        return AgentRelease::query()->create([
            'id' => (string) Str::uuid(),
            'version' => '1.7.0',
            'platform' => 'windows-x64',
            'file_name' => 'dms-agent-1.7.0-win-x64.zip',
            'storage_path' => 'agent-releases/builds/dms-agent-1.7.0-win-x64.zip',
            'size_bytes' => 10,
            'sha256' => $sha256,
            'notes' => null,
            'is_active' => true,
        ]);
    }

    private function device(): Device
    {
        return Device::query()->create([
            'id' => (string) Str::uuid(),
            'hostname' => 'LAB-PC-01',
            'os_name' => 'Windows',
            'os_version' => '10.0.26300',
            'status' => 'online',
            'last_seen_at' => now(),
            'agent_version' => '1.6.2',
        ]);
    }

    public function test_push_queues_a_signed_update_job_for_one_device_by_host_name(): void
    {
        $release = $this->release(str_repeat('a', 64));
        $device = $this->device();

        $this->artisan('dms:agent:release', ['action' => 'push', '--device' => 'LAB-PC-01', '--base-url' => 'http://192.0.2.10:9276'])
            ->assertSuccessful();

        $job = DmsJob::query()->where('job_type', 'update_agent')->firstOrFail();
        $this->assertSame($device->id, $job->target_id);
        $this->assertSame(str_repeat('a', 64), $job->payload['sha256']);
        $this->assertSame($release->id, $job->payload['release_id']);
        $this->assertStringStartsWith('http://192.0.2.10:9276/', $job->payload['download_url']);
        $this->assertSame(1, JobRun::query()->where('job_id', $job->id)->where('device_id', $device->id)->where('status', 'pending')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'agent.update.push.cli']);
    }

    public function test_push_refuses_localhost_links_unknown_devices_and_releases_without_a_hash(): void
    {
        $this->device();
        $this->release(str_repeat('b', 64));

        $this->artisan('dms:agent:release', ['action' => 'push', '--device' => 'LAB-PC-01', '--base-url' => 'http://127.0.0.1:9276'])->assertFailed();
        $this->artisan('dms:agent:release', ['action' => 'push', '--device' => 'NO-SUCH-PC', '--base-url' => 'http://192.0.2.10'])->assertFailed();

        AgentRelease::query()->update(['sha256' => '']);
        $this->artisan('dms:agent:release', ['action' => 'push', '--device' => 'LAB-PC-01', '--base-url' => 'http://192.0.2.10'])->assertFailed();

        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_list_and_unknown_action(): void
    {
        $this->release(str_repeat('c', 64));

        $this->artisan('dms:agent:release', ['action' => 'list'])->assertSuccessful();
        $this->artisan('dms:agent:release', ['action' => 'nope'])->assertFailed();
    }

    public function test_push_refuses_a_downgrade_unless_forced(): void
    {
        $release = $this->release(str_repeat('d', 64)); // 1.7.0
        $device = $this->device();
        $device->forceFill(['agent_version' => '1.7.1+abc123'])->save();

        $this->artisan('dms:agent:release', ['action' => 'push', '--device' => 'LAB-PC-01', '--base-url' => 'http://192.0.2.10:9276'])->assertFailed();
        $this->assertSame(0, DmsJob::query()->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'agent.update.push.refused_downgrade']);

        $this->artisan('dms:agent:release', ['action' => 'push', '--device' => 'LAB-PC-01', '--base-url' => 'http://192.0.2.10:9276', '--allow-downgrade' => true])->assertSuccessful();
        $this->assertSame(1, DmsJob::query()->where('job_type', 'update_agent')->count());
        $this->assertSame($release->id, DmsJob::query()->firstOrFail()->payload['release_id']);
    }

    public function test_the_same_version_and_an_unknown_device_version_are_not_downgrades(): void
    {
        $this->release(str_repeat('e', 64)); // 1.7.0
        $device = $this->device();
        $device->forceFill(['agent_version' => '1.7.0'])->save();
        $this->artisan('dms:agent:release', ['action' => 'push', '--device' => 'LAB-PC-01', '--base-url' => 'http://192.0.2.10:9276'])->assertSuccessful();

        $this->assertFalse(\App\Services\Agent\AgentVersionGuard::isDowngrade('unknown', '1.7.0'));
        $this->assertFalse(\App\Services\Agent\AgentVersionGuard::isDowngrade('1.6.2', '1.7.0'));
        $this->assertTrue(\App\Services\Agent\AgentVersionGuard::isDowngrade('1.10.0', '1.9.9'));
        $this->assertTrue(\App\Services\Agent\AgentVersionGuard::crossesKeyFormatBoundary('1.7.1', '1.6.2'));
        $this->assertFalse(\App\Services\Agent\AgentVersionGuard::crossesKeyFormatBoundary('1.7.1', '1.7.0'));
    }

    public function test_build_refuses_a_version_below_the_source_feature_level_or_not_a_number(): void
    {
        // TESTPC once reported 1.0.0 and every version-gated feature refused it; the command line build now has the dashboard's check.
        $this->artisan('dms:agent:release', ['action' => 'build', 'version' => '1.0.0'])->assertFailed();
        $this->artisan('dms:agent:release', ['action' => 'build', 'version' => 'latest'])->assertFailed();
        $this->assertSame(0, AgentRelease::query()->count());
    }
}
