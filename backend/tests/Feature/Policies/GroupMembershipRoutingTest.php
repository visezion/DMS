<?php

namespace Tests\Feature\Policies;

use App\Models\AuditLog;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\EnrollmentToken;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** removeGroupMember goes through DeviceGroupMembership::leave(); a kit or seal enrolment backfills the group's policies. */
class GroupMembershipRoutingTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private DeviceGroup $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->group = $this->makeGroup([], 'Print lab');
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab', 'slug' => 'lab-'.Str::random(5), 'category' => 'security', 'status' => 'active']);
        $version = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => 'active']);
        PolicyRule::query()->create(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'order_index' => 0, 'rule_type' => 'registry',
            'rule_config' => ['path' => 'HKLM\\SOFTWARE\\Policies\\Lab', 'name' => 'Locked', 'type' => 'DWORD', 'value' => 1], 'enforce' => true]);
        DB::table('policy_assignments')->insert(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'target_type' => 'group', 'target_id' => $this->group->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_remove_group_member_queues_the_same_removal_work_as_leave(): void
    {
        $device = $this->makeDevice(['hostname' => 'PC-LEAVE']);
        DB::table('device_group_memberships')->insert(['device_group_id' => $this->group->id, 'device_id' => $device->id, 'created_at' => now()]);
        $this->actingAs($this->makeSuperAdmin());

        $this->delete(route('admin.groups.members.remove', [$this->group->id, $device->id]))->assertRedirect()->assertSessionHas('status');

        $this->assertFalse(DB::table('device_group_memberships')->where('device_id', $device->id)->exists());
        $audit = AuditLog::query()->where('action', 'group.member.remove.web')->latest()->firstOrFail();
        $after = (array) $audit->after;
        $this->assertTrue($after['deleted']);
        $this->assertGreaterThanOrEqual(1, $after['queued_policy_remove_jobs'] + $after['queued_policy_reconcile_jobs']);
        $this->assertTrue(DmsJob::query()->where('target_type', 'device')->where('target_id', $device->id)->exists());

        // A second removal changes nothing and says so.
        $this->delete(route('admin.groups.members.remove', [$this->group->id, $device->id]))->assertSessionHas('status', 'Device was not a member of this group.');
    }

    public function test_a_kit_enrolment_gets_the_policies_of_its_group(): void
    {
        $raw = Str::random(32);
        EnrollmentToken::query()->create([
            'id' => (string) Str::uuid(), 'token_hash' => hash('sha256', $raw), 'expires_at' => now()->addHour(),
            'purpose' => 'kit', 'group_id' => $this->group->id, 'max_uses' => 5,
        ]);
        $response = $this->postJson('/api/v1/device/enroll', [
            'enrollment_token' => $raw,
            'csr_pem' => '-----BEGIN CERTIFICATE REQUEST-----abc',
            'request_signing_public_key' => base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())),
            'device_facts' => ['hostname' => 'PC-KIT', 'os_name' => 'Windows 11', 'os_version' => '23H2', 'serial_number' => 'K1', 'agent_version' => '1.0.0'],
        ])->assertStatus(201);
        $deviceId = $response->json('device_id');

        $this->assertTrue(DB::table('device_group_memberships')->where('device_group_id', $this->group->id)->where('device_id', $deviceId)->exists());
        $this->assertTrue(DmsJob::query()->where('target_type', 'device')->where('target_id', $deviceId)->exists(), 'the new PC should get the group policy queued');
    }

    public function test_a_re_enrolling_group_member_is_not_backfilled_twice(): void
    {
        $device = $this->makeDevice(['hostname' => 'PC-SEAL', 'serial_number' => 'S1']);
        DB::table('device_group_memberships')->insert(['device_group_id' => $this->group->id, 'device_id' => $device->id, 'created_at' => now()]);
        $raw = Str::random(32);
        EnrollmentToken::query()->create([
            'id' => (string) Str::uuid(), 'token_hash' => hash('sha256', $raw), 'expires_at' => now()->addHour(),
            'purpose' => 'rebind', 'device_id' => $device->id, 'group_id' => $this->group->id, 'max_uses' => 1,
        ]);
        $this->postJson('/api/v1/device/enroll', [
            'enrollment_token' => $raw,
            'csr_pem' => '-----BEGIN CERTIFICATE REQUEST-----abc',
            'request_signing_public_key' => base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())),
            'device_facts' => ['hostname' => 'PC-SEAL', 'os_name' => 'Windows 11', 'os_version' => '23H2', 'serial_number' => 'S1', 'agent_version' => '1.0.0'],
        ])->assertStatus(201);

        $this->assertFalse(DmsJob::query()->where('job_type', 'apply_policy')->where('target_type', 'device')->where('target_id', $device->id)->exists());
    }
}
