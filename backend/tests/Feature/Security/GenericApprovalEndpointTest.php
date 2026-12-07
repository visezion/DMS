<?php

namespace Tests\Feature\Security;

use App\Models\ApprovalRequest;
use App\Services\Protection\ProtectionApprovalGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** The generic approve/reject endpoints only flip a status row, so they refuse every approval type that has its own password-confirmed flow. */
class GenericApprovalEndpointTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function approval(string $type): ApprovalRequest
    {
        return ApprovalRequest::query()->create([
            'request_type' => $type, 'request_ref_id' => (string) Str::uuid(), 'risk_level' => 'high', 'reason' => 'test',
            'requested_by' => null, 'required_role' => 'remediation.approve', 'status' => 'pending', 'expires_at' => now()->addDay(),
        ]);
    }

    public function test_the_generic_endpoints_refuse_every_type_with_its_own_flow(): void
    {
        $api = $this->bearer($this->makeUser(['remediation.approve']));
        $types = array_merge(array_keys(ProtectionApprovalGuard::OWN_FLOWS), ProtectionApprovalGuard::REQUEST_TYPES);
        foreach (['job_privileged_exec', 'identity_role_rule', 'change_request', 'remediation_plan', 'policy_privileged_exec', 'automation_run', 'laps_reveal', 'local_admin_grant'] as $must) {
            $this->assertContains($must, $types);
        }

        foreach ($types as $type) {
            $approval = $this->approval($type);
            $this->postJson('/api/v1/admin/approvals/'.$approval->id.'/approve', [], $api)->assertStatus(409);
            $this->postJson('/api/v1/admin/approvals/'.$approval->id.'/reject', [], $api)->assertStatus(409);
            $this->assertSame('pending', $approval->refresh()->status, $type.' must stay pending');
        }
    }

    public function test_the_approval_center_endpoints_refuse_them_too(): void
    {
        $this->actingAs($this->makeUser(['remediation.approve']));
        foreach (['job_privileged_exec', 'identity_role_rule', 'change_request'] as $type) {
            $approval = $this->approval($type);
            $this->post(route('admin.intelligence.approvals.approve', $approval->id))->assertStatus(409);
            $this->post(route('admin.intelligence.approvals.reject', $approval->id))->assertStatus(409);
            $this->assertSame('pending', $approval->refresh()->status);
        }
    }

    public function test_a_genuinely_generic_type_can_still_be_decided(): void
    {
        $api = $this->bearer($this->makeUser(['remediation.approve']));
        $approval = $this->approval('some_generic_request');
        $this->postJson('/api/v1/admin/approvals/'.$approval->id.'/approve', [], $api)->assertOk();
        $this->assertSame('approved', $approval->refresh()->status);
    }
}
