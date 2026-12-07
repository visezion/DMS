<?php

namespace Tests\Feature\Protection;

use App\Exceptions\ProtectionException;
use App\Models\ApprovalRequest;
use App\Models\DeviceProtectionState;
use App\Models\DmsJob;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\ProtectionActionCatalog;
use App\Services\Protection\ProtectionCommandService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class DiscardMaintenanceCommandTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function engineDevice(): \App\Models\Device
    {
        $device = $this->makeDevice();
        DeviceProtectionState::query()->create([
            'id' => (string) Str::uuid(), 'device_id' => $device->id, 'tenant_id' => $device->tenant_id, 'engine_installed' => true,
            'engine_version' => '0.6.2', 'effective_state' => 'maintenance', 'display_status' => 'maintenance', 'reported_at' => now(),
        ]);

        return $device;
    }

    private function submit(array $deviceIds, int $by, array $params = [], ?string $reason = 'Update broke the lab image'): \App\Services\Protection\CommandBatchResult
    {
        return app(ProtectionCommandService::class)->submit(new CommandSubmission(action: 'discard_maintenance', params: $params, deviceIds: $deviceIds, reason: $reason, requestedBy: $by));
    }

    public function test_catalog_entry_is_manage_always_approval_with_a_reason(): void
    {
        $this->assertSame('protection_discard_maintenance', ProtectionActionCatalog::jobType('discard_maintenance'));
        $this->assertSame('protection.manage', ProtectionActionCatalog::permission('discard_maintenance'));
        $this->assertTrue(ProtectionActionCatalog::requiresApproval('discard_maintenance', 'human'));
        $this->assertTrue((bool) ProtectionActionCatalog::definition('discard_maintenance')['reason_required']);
    }

    public function test_a_password_confirmed_request_creates_the_job_at_once_in_the_admins_name(): void
    {
        $admin = $this->makeUser(['protection.manage']);
        $device = $this->engineDevice();

        $result = app(ProtectionCommandService::class)->submit(new CommandSubmission(
            action: 'discard_maintenance', params: [], deviceIds: [$device->id], reason: 'Update broke the lab image', requestedBy: $admin->id, confirmedBy: $admin,
        ));

        $this->assertFalse($result->pendingApproval());
        $this->assertSame('queued', $result->commands[0]->status);
        $this->assertSame(1, DmsJob::query()->where('job_type', 'protection_discard_maintenance')->count());
        $approval = ApprovalRequest::query()->where('request_type', 'protection_batch')->firstOrFail();
        $this->assertSame('approved', $approval->status);
        $this->assertSame($admin->id, (int) $approval->decided_by);
    }

    public function test_an_unconfirmed_request_waits_for_approval_then_creates_the_agent_job_with_the_restart_and_reason(): void
    {
        $requester = $this->makeUser(['protection.manage']);
        $approver = $this->makeUser(['protection.manage']);
        $device = $this->engineDevice();

        $result = $this->submit([$device->id], $requester->id, ['restart' => ['when' => 'now', 'delay_seconds' => 120]]);

        $this->assertTrue($result->pendingApproval());
        $this->assertSame(0, DmsJob::query()->count());

        $approval = ApprovalRequest::query()->where('request_type', 'protection_batch')->firstOrFail();
        $released = app(ProtectionCommandService::class)->approve($approval, $approver, 'ok');

        $job = DmsJob::query()->findOrFail($released[0]->job_id);
        $this->assertSame('protection_discard_maintenance', $job->job_type);
        $this->assertSame('now', $job->payload['restart']['when']);
        $this->assertSame(120, $job->payload['restart']['delay_seconds']);
        $this->assertSame('Update broke the lab image', $job->payload['reason']);
        $this->assertArrayNotHasKey('maintenance_id', $job->payload);
    }

    public function test_a_reason_is_required_and_a_bad_maintenance_id_is_refused(): void
    {
        $user = $this->makeUser(['protection.manage']);
        $device = $this->engineDevice();

        try {
            $this->submit([$device->id], $user->id, [], null);
            $this->fail('A reason is required.');
        } catch (ProtectionException $e) {
            $this->assertNotSame('', $e->getMessage());
        }

        $this->expectException(ProtectionException::class);
        $this->submit([$device->id], $user->id, ['maintenance_id' => 'nope']);
    }

    public function test_the_ai_can_not_discard_maintenance(): void
    {
        $this->assertContains(ProtectionActionCatalog::DISCARD_MAINTENANCE, \App\Domain\Remediation\ProtectionAiActions::HUMAN_ONLY_MODULE_ACTIONS);
    }
}
