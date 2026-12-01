<?php

namespace Tests\Feature\Identity;

use App\Models\ApprovalRequest;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\Identity\LapsAccount;
use App\Models\Identity\LapsKey;
use App\Models\Identity\TempAdminGrant;
use App\Models\AuditLog;
use App\Models\JobRun;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Identity\DirectoryException;
use App\Services\Identity\IdentityJobs;
use App\Services\Identity\IdentitySettings;
use App\Services\Identity\LapsCrypto;
use App\Services\Identity\LapsService;
use App\Services\Identity\TempAdminService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

class LapsAndAccessTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    private const PASSWORD = 'Passw0rd!long';

    private function admin(string $name = 'Admin'): User
    {
        return $this->grantSuperAdmin(User::factory()->create(['name' => $name, 'password' => self::PASSWORD]));
    }

    private function device(): Device
    {
        return Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'PC-'.Str::random(4), 'os_name' => 'Windows 11', 'agent_version' => '1', 'status' => 'online', 'tags' => []]);
    }

    private function laps(): LapsService
    {
        return app(LapsService::class);
    }

    private function jobFor(string $type, string $deviceId): DmsJob
    {
        return DmsJob::query()->where('job_type', $type)->where('target_id', $deviceId)->latest('created_at')->firstOrFail();
    }

    /** What the agent does: seal a new password for the server key from the (signed) job payload and report it. */
    private function agentRotates(DmsJob $job, string $password, ?string $forAccount = null, ?string $forDevice = null): void
    {
        $p = $job->payload;
        $sealed = app(LapsCrypto::class)->seal($password, $p['server_public_key'], $p['key_id'], $forDevice ?? $job->target_id, $forAccount ?? $p['account']);
        $run = JobRun::query()->where('job_id', $job->id)->firstOrFail();
        $run->update(['status' => 'success', 'result_payload' => ['account' => $p['account'], 'generation' => $p['generation'], 'sealed' => $sealed]]);
        $job->update(['status' => 'success']);
    }

    // ---- crypto --------------------------------------------------------------------------------------

    public function test_sealed_secret_round_trip_is_bound_to_device_and_account_and_detects_tampering(): void
    {
        $c = app(LapsCrypto::class);
        $key = $c->activeKey();
        $pub = $c->publicKeyB64($key);
        $device = (string) Str::uuid();

        $sealed = $c->seal('c0rrect-Horse-battery', $pub, $key->id, $device, 'dmsadmin');
        $this->assertStringStartsWith('v1.'.$key->id.'.', $sealed);
        $this->assertSame('c0rrect-Horse-battery', $c->open($sealed, $device, 'DMSAdmin')); // account name is case-insensitive in the binding

        foreach ([[(string) Str::uuid(), 'dmsadmin'], [$device, 'other']] as [$d, $a]) {
            try {
                $c->open($sealed, $d, $a);
                $this->fail('opened for the wrong device/account');
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
        $parts = explode('.', $sealed);
        $parts[4] = strrev($parts[4]);
        $this->expectException(\RuntimeException::class);
        $c->open(implode('.', $parts), $device, 'dmsadmin');
    }

    /**
     * Cross-implementation vector: this blob was produced by the agent's C# SealedSecret.Seal (agent/src/Dms.Agent.Core/Identity) for the
     * fixed server key below; the same key and scheme are pinned in the agent's IdentityTests from the PHP side.
     */
    public function test_a_blob_sealed_by_the_agent_csharp_implementation_opens_on_the_server(): void
    {
        $private = "-----BEGIN PRIVATE KEY-----
MIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQgIeBmxIDEt4ugXxdJ
wGGzqT3gMUvjSMKM7JSNo33iKmChRANCAASRvPMMTuGjlSWHDG17BriarMouNHbG
mPzR62Uvm/DfIQGzdXznP7Hqkx7xeyCv3swMNPoFXZFNqJJ9oM0LUgE0
-----END PRIVATE KEY-----
";
        LapsKey::query()->create([
            'id' => '9675bb649f27a984',
            'public_pem' => \App\Support\OpenSslKeys::derToPem((string) base64_decode('MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEkbzzDE7ho5Ulhwxtewa4mqzKLjR2xpj80etlL5vw3yEBs3V85z+x6pMe8Xsgr97MDDT6BV2RTaiSfaDNC1IBNA==', true)),
            'private_encrypted' => \Illuminate\Support\Facades\Crypt::encryptString($private),
        ]);
        $sealed = 'v1.9675bb649f27a984.MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAElQNpMuSeis2xBIlYbaSGo8EdL7hy2uYJwSYKE6LQsS_S8UHO2Yk7_953cJpSM5YnguItG4DuuSFqqwGxlzyD0w.OquDiAvO1uTB2S6p.0dj86pdpXNpGNjW-cOcJCeE.2IsbMCTFK2YEMZdkHXr-sQ';
        $this->assertSame('Interop-Pass-123!', app(LapsCrypto::class)->open($sealed, '11111111-2222-3333-4444-555555555555', 'DMSAdmin'));
        $this->assertSame('Interop-Pass-123!', app(LapsCrypto::class)->open($sealed, '11111111-2222-3333-4444-555555555555', 'dmsadmin'));
    }

    public function test_two_seals_of_the_same_password_differ_and_old_keys_stay_readable_after_rotation(): void
    {
        $c = app(LapsCrypto::class);
        $k1 = $c->activeKey();
        $d = (string) Str::uuid();
        $a = $c->seal('same', $c->publicKeyB64($k1), $k1->id, $d, 'x');
        $b = $c->seal('same', $c->publicKeyB64($k1), $k1->id, $d, 'x');
        $this->assertNotSame($a, $b);

        $k2 = $c->rotateKey();
        $this->assertNotSame($k1->id, $k2->id);
        $this->assertSame($k2->id, $c->activeKey()->id);
        $this->assertSame('same', $c->open($a, $d, 'x'));
        $this->assertNotNull(LapsKey::query()->find($k1->id)->retired_at);
    }

    public function test_server_private_key_is_encrypted_at_rest(): void
    {
        $key = app(LapsCrypto::class)->activeKey();
        $raw = (string) DB::table('identity_laps_keys')->where('id', $key->id)->value('private_encrypted');
        $this->assertStringNotContainsString('PRIVATE KEY', $raw);
        $this->assertArrayNotHasKey('private_encrypted', $key->toArray());
    }

    // ---- rotation and escrow -------------------------------------------------------------------------

    public function test_enrol_queues_a_rotation_and_the_result_is_escrowed_and_scrubbed(): void
    {
        $device = $this->device();
        $admin = $this->admin();
        $account = $this->laps()->enroll($device, 'dmsadmin', $admin->id);
        $job = $this->jobFor(IdentityJobs::ROTATE, $device->id);
        $this->assertSame('dmsadmin', $job->payload['account']);
        $this->assertSame(1, $job->payload['generation']);
        $this->assertNotEmpty($job->payload['server_public_key']);
        $this->assertSame($account->id, $job->payload['laps_account_id']);
        $this->assertArrayNotHasKey('password', $job->payload);

        $this->agentRotates($job, 'Sup3r-Secret-Pass');
        $account->refresh();
        $this->assertSame('ok', $account->status);
        $this->assertSame(1, $account->generation);
        $this->assertNotNull($account->next_rotation_at);
        $this->assertStringNotContainsString('Sup3r-Secret-Pass', (string) $account->sealed);
        $this->assertSame('[escrowed]', JobRun::query()->first()->result_payload['sealed']);
        $this->assertStringNotContainsString('Sup3r-Secret-Pass', json_encode(DB::table('laps_accounts')->get()));
        $this->assertStringNotContainsString('Sup3r-Secret-Pass', json_encode(DB::table('audit_logs')->get()));
        $this->assertNull($account->last_error);
    }

    public function test_results_for_another_device_or_an_old_generation_are_ignored_and_failures_are_recorded(): void
    {
        $device = $this->device();
        $account = $this->laps()->enroll($device, 'dmsadmin');
        $job = $this->jobFor(IdentityJobs::ROTATE, $device->id);
        $this->agentRotates($job, 'first-pass');
        $first = $account->fresh()->sealed;

        // replay of an older generation does not overwrite
        $run = JobRun::query()->where('job_id', $job->id)->first();
        $run->update(['status' => 'failed']); // flip and flip back
        $run->update(['status' => 'success', 'result_payload' => ['sealed' => 'v1.x.y.z.a.b', 'generation' => 1]]);
        $this->assertSame($first, $account->fresh()->sealed);

        // a failed rotation is shown, the old password stays valid
        $this->laps()->queueRotate($account->fresh(), null, 'test');
        $job2 = $this->jobFor(IdentityJobs::ROTATE, $device->id);
        JobRun::query()->where('job_id', $job2->id)->first()->update(['status' => 'failed', 'result_payload' => ['error' => 'E_ACCOUNT_MISSING']]);
        $account->refresh();
        $this->assertSame('ok', $account->status);
        $this->assertSame('E_ACCOUNT_MISSING', $account->last_error);
        $this->assertSame($first, $account->sealed);
    }

    public function test_a_sealed_secret_for_a_different_account_is_stored_but_flagged(): void
    {
        $device = $this->device();
        $account = $this->laps()->enroll($device, 'dmsadmin');
        $this->agentRotates($this->jobFor(IdentityJobs::ROTATE, $device->id), 'pw', 'someone-else');
        $this->assertStringContainsString('could not be verified', (string) $account->fresh()->last_error);
    }

    // ---- reveal --------------------------------------------------------------------------------------

    private function escrowed(string $password = 'Revealed-Pass-42'): array
    {
        $device = $this->device();
        $account = $this->laps()->enroll($device, 'dmsadmin');
        $this->agentRotates($this->jobFor(IdentityJobs::ROTATE, $device->id), $password);

        return [$device, $account->fresh()];
    }

    public function test_reveal_needs_permission_reauthentication_a_reason_and_is_audited_without_the_password(): void
    {
        [$device, $account] = $this->escrowed();
        $admin = $this->admin();

        // no permission
        $plain = $this->grantTenantPermissions(User::factory()->create(['password' => self::PASSWORD]), ['directory.view']);
        $this->actingAs($plain)->post('/admin/directory/laps/'.$account->id.'/reveal', ['current_password' => self::PASSWORD, 'reason' => 'x'])->assertForbidden();

        // wrong password
        $this->actingAs($admin)->post('/admin/directory/laps/'.$account->id.'/reveal', ['current_password' => 'wrong', 'reason' => 'x'])->assertSessionHasErrors('directory');
        $this->assertNull($account->fresh()->last_revealed_at);
        $this->assertTrue(AuditLog::query()->where('action', 'laps.reveal_denied')->exists());

        // no reason
        $this->actingAs($admin)->post('/admin/directory/laps/'.$account->id.'/reveal', ['current_password' => self::PASSWORD, 'reason' => ''])->assertSessionHasErrors('reason');

        $r = $this->actingAs($admin)->post('/admin/directory/laps/'.$account->id.'/reveal', ['current_password' => self::PASSWORD, 'reason' => 'Ticket 123: fix printer']);
        $r->assertOk()->assertSee('Revealed-Pass-42');
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
        $account->refresh();
        $this->assertNotNull($account->last_revealed_at);
        $this->assertSame($admin->id, (int) $account->last_revealed_by);
        $this->assertNotNull($account->reveal_rotation_due_at);

        $audit = AuditLog::query()->where('action', 'laps.revealed')->first();
        $this->assertSame($admin->id, (int) $audit->actor_user_id);
        $this->assertSame('Ticket 123: fix printer', $audit->after['reason']);
        $this->assertStringNotContainsString('Revealed-Pass-42', json_encode(DB::table('audit_logs')->get()));
        $this->assertStringNotContainsString('Revealed-Pass-42', json_encode(session()->all()));
        // the list page and the account page never contain it
        $this->actingAs($admin)->get('/admin/directory/laps/'.$account->id)->assertOk()->assertDontSee('Revealed-Pass-42');
    }

    public function test_after_a_reveal_the_password_is_rotated_automatically(): void
    {
        [$device, $account] = $this->escrowed();
        $admin = $this->admin();
        $this->laps()->reveal($account, $admin, self::PASSWORD, 'need it');

        $this->assertSame(0, $this->laps()->queueDue()); // not yet: the person needs a few minutes to use it
        $this->travel(20)->minutes();
        $this->assertSame(1, $this->laps()->queueDue());
        $job = DmsJob::query()->where('job_type', IdentityJobs::ROTATE)->latest('created_at')->first();
        $this->assertSame('rotate after reveal', $job->payload['reason']);
        $this->assertSame(2, $job->payload['generation']);
        $this->assertSame(0, $this->laps()->queueDue()); // already in flight
        $this->agentRotates($job, 'Brand-New-Pass-77');
        $this->assertSame('Brand-New-Pass-77', $this->laps()->reveal($account->fresh(), $admin, self::PASSWORD, 'again'));
    }

    public function test_scheduled_rotation_is_queued_when_due(): void
    {
        $device = $this->device();
        $account = $this->laps()->enroll($device, 'dmsadmin', null, 24);
        $this->agentRotates($this->jobFor(IdentityJobs::ROTATE, $device->id), 'p1');
        $this->assertSame(0, $this->laps()->queueDue());
        $this->travel(25)->hours();
        $this->assertSame(1, $this->laps()->queueDue());
        $this->artisan('dms:identity:run-due')->assertSuccessful();
    }

    public function test_reveal_with_approval_policy_needs_a_second_person_and_the_approval_is_single_use(): void
    {
        [$device, $account] = $this->escrowed();
        app(IdentitySettings::class)->set('identity.laps.reveal_requires_approval', true);
        $requester = $this->admin('Requester');
        $approver = $this->admin('Approver');

        try {
            $this->laps()->reveal($account, $requester, self::PASSWORD, 'need');
            $this->fail('revealed without approval');
        } catch (DirectoryException $e) {
            $this->assertStringContainsString('approve', $e->getMessage());
        }
        $approval = $this->laps()->requestReveal($account, $requester, 'Printer is down');
        try {
            $this->laps()->decide($approval, $requester, true);
            $this->fail('self-approval accepted');
        } catch (DirectoryException) {
        }
        try {
            $this->laps()->reveal($account, $requester, self::PASSWORD, 'need');
            $this->fail('revealed while pending');
        } catch (DirectoryException) {
        }

        $this->laps()->decide($approval, $approver, true);
        $this->assertSame('Revealed-Pass-42', $this->laps()->reveal($account->fresh(), $requester, self::PASSWORD, 'need'));
        $this->assertSame('executed', $approval->fresh()->status);
        $this->expectException(DirectoryException::class); // single use
        $this->laps()->reveal($account->fresh(), $requester, self::PASSWORD, 'need again');
    }

    public function test_approval_pages_and_the_generic_approval_api_refuse_to_decide_identity_requests(): void
    {
        [$device, $account] = $this->escrowed();
        app(IdentitySettings::class)->set('identity.laps.reveal_requires_approval', true);
        $requester = $this->admin('Requester');
        $approver = $this->admin('Approver');
        $approval = $this->laps()->requestReveal($account, $requester, 'because');

        Sanctum::actingAs($approver, ['*']);
        $this->postJson('/api/v1/admin/approvals/'.$approval->id.'/approve')->assertStatus(409);
        $this->assertSame('pending', $approval->fresh()->status);

        $this->actingAs($requester)->post('/admin/directory/laps/approvals/'.$approval->id, ['decision' => 'approve'])->assertSessionHasErrors('directory');
        $this->actingAs($approver)->post('/admin/directory/laps/approvals/'.$approval->id, ['decision' => 'approve'])->assertRedirect();
        $this->assertSame('approved', $approval->fresh()->status);
    }

    public function test_generic_job_endpoint_cannot_create_identity_jobs(): void
    {
        $device = $this->device();
        Sanctum::actingAs($this->admin(), ['*']);
        foreach ([IdentityJobs::ROTATE, IdentityJobs::GRANT, IdentityJobs::REVOKE] as $type) {
            $this->postJson('/api/v1/admin/jobs', ['job_type' => $type, 'payload' => ['account' => 'x'], 'target_type' => 'device', 'target_id' => $device->id])->assertStatus(403);
        }
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_laps_pages(): void
    {
        $device = $this->device();
        $admin = $this->admin();
        $this->actingAs($admin)->post('/admin/directory/laps', ['device_id' => $device->id, 'account_name' => 'dmsadmin'])->assertRedirect();
        $this->actingAs($admin)->post('/admin/directory/laps', ['device_id' => $device->id, 'account_name' => 'bad/name'])->assertSessionHasErrors('directory');
        $this->actingAs($admin)->get('/admin/directory/laps')->assertOk()->assertSee('dmsadmin')->assertSee($device->hostname);
        $account = LapsAccount::query()->first();
        $this->actingAs($admin)->get('/admin/directory/laps/'.$account->id)->assertOk()->assertSee('No password is stored yet');
        $this->actingAs($admin)->post('/admin/directory/laps/'.$account->id.'/rotate')->assertRedirect();
        $this->assertSame(2, DmsJob::query()->where('job_type', IdentityJobs::ROTATE)->count());
    }

    // ---- temporary admin rights ----------------------------------------------------------------------

    private function access(): TempAdminService
    {
        return app(TempAdminService::class);
    }

    public function test_temporary_admin_request_approve_grant_expire_and_audit(): void
    {
        $device = $this->device();
        $helpdesk = $this->admin('Helpdesk');
        $approver = $this->admin('Approver');

        $grant = $this->access()->request($device, 'alice', 60, 'Install lab software', 'T-9', $helpdesk);
        $this->assertSame('requested', $grant->status);
        $approval = ApprovalRequest::query()->find($grant->approval_request_id);
        $this->assertSame('local_admin_grant', $approval->request_type);
        $this->assertSame(0, DmsJob::query()->where('job_type', IdentityJobs::GRANT)->count()); // nothing runs before approval

        try {
            $this->access()->decide($grant, $helpdesk, true);
            $this->fail('self approval');
        } catch (DirectoryException $e) {
            $this->assertStringContainsString('second person', $e->getMessage());
        }

        $this->access()->decide($grant, $approver, true);
        $job = $this->jobFor(IdentityJobs::GRANT, $device->id);
        $this->assertSame(['grant_id' => $grant->id, 'account' => 'alice', 'minutes' => 60, 'reason' => 'Install lab software', 'ticket' => 'T-9'], $job->payload);

        // the agent reports that the rights started
        JobRun::query()->where('job_id', $job->id)->first()->update(['status' => 'success', 'result_payload' => ['granted_at' => now()->toIso8601String(), 'expires_at' => now()->addMinutes(60)->toIso8601String()]]);
        $grant->refresh();
        $this->assertSame('active', $grant->status);
        $this->assertEqualsWithDelta(now()->addMinutes(60)->timestamp, $grant->expires_at->timestamp, 5);

        // time passes: the server marks it expired and queues an idempotent revoke as a safety net
        $this->assertSame(0, $this->access()->sweepExpired());
        $this->travel(61)->minutes();
        $this->assertSame(1, $this->access()->sweepExpired());
        $this->assertSame('expired', $grant->fresh()->status);
        $revoke = $this->jobFor(IdentityJobs::REVOKE, $device->id);
        $this->assertSame($grant->id, $revoke->payload['grant_id']);

        $actions = AuditLog::query()->pluck('action')->all();
        foreach (['access.grant_requested', 'access.grant_approved', 'access.grant_started', 'access.grant_expired'] as $a) {
            $this->assertContains($a, $actions);
        }
    }

    public function test_early_revoke_and_cancel_before_start(): void
    {
        $device = $this->device();
        $a = $this->admin('A');
        $b = $this->admin('B');

        $grant = $this->access()->request($device, 'bob', 30, 'why', null, $a);
        $this->access()->decide($grant, $b, true);
        $job = $this->jobFor(IdentityJobs::GRANT, $device->id);
        JobRun::query()->where('job_id', $job->id)->first()->update(['status' => 'success', 'result_payload' => []]);
        $this->assertSame('active', $grant->fresh()->status);

        $this->access()->revoke($grant->fresh(), $b);
        $this->assertSame('revoking', $grant->fresh()->status);
        $revokeJob = $this->jobFor(IdentityJobs::REVOKE, $device->id);
        JobRun::query()->where('job_id', $revokeJob->id)->first()->update(['status' => 'success', 'result_payload' => []]);
        $this->assertSame('revoked', $grant->fresh()->status);
        $this->assertNotNull($grant->fresh()->revoked_at);

        // a request that was approved but never reached the computer can be cancelled, and the queued job is withdrawn
        $g2 = $this->access()->request($device, 'carol', 30, 'why', null, $a);
        $this->access()->decide($g2, $b, true);
        $this->access()->revoke($g2->fresh(), $a);
        $this->assertSame('revoked', $g2->fresh()->status);
        $this->assertSame('cancelled', DmsJob::query()->find($g2->fresh()->grant_job_id)->status);
    }

    public function test_rejected_failed_and_invalid_requests(): void
    {
        $device = $this->device();
        $a = $this->admin('A');
        $b = $this->admin('B');

        foreach ([[$device, 'alice', 2], [$device, 'alice', 5000], [$device, 'Administrator', 30], [$device, 'bad name!', 30], [$device, 'alice', 30, '']] as $args) {
            try {
                $this->access()->request($args[0], $args[1], $args[2], $args[3] ?? 'why', null, $a);
                $this->fail('accepted '.json_encode($args));
            } catch (DirectoryException) {
                $this->addToAssertionCount(1);
            }
        }
        $g = $this->access()->request($device, 'LAB\\alice', 30, 'why', null, $a);
        $this->access()->decide($g, $b, false, 'not now');
        $this->assertSame('rejected', $g->fresh()->status);
        $this->assertSame(0, DmsJob::query()->where('job_type', IdentityJobs::GRANT)->count());
        try {
            $this->access()->decide($g->fresh(), $b, true);
            $this->fail('decided twice');
        } catch (DirectoryException) {
        }

        $g2 = $this->access()->request($device, 'dave', 30, 'why', null, $a);
        $this->access()->decide($g2, $b, true);
        JobRun::query()->where('job_id', $this->jobFor(IdentityJobs::GRANT, $device->id)->id)->first()->update(['status' => 'failed', 'result_payload' => ['error' => 'E_NO_SUCH_ACCOUNT']]);
        $this->assertSame('failed', $g2->fresh()->status);
        $this->assertSame('E_NO_SUCH_ACCOUNT', $g2->fresh()->last_error);
    }

    public function test_a_grant_result_cannot_be_applied_from_another_device(): void
    {
        $device = $this->device();
        $other = $this->device();
        $a = $this->admin('A');
        $b = $this->admin('B');
        $g = $this->access()->request($device, 'eve', 30, 'why', null, $a);
        $this->access()->decide($g, $b, true);
        $job = $this->jobFor(IdentityJobs::GRANT, $device->id);
        $run = JobRun::query()->where('job_id', $job->id)->first();
        $run->update(['device_id' => $other->id]);
        $run->update(['status' => 'success', 'result_payload' => []]);
        $this->assertSame('approved', $g->fresh()->status);
    }

    public function test_access_pages_and_permission_split(): void
    {
        $device = $this->device();
        $a = $this->admin('A');
        $b = $this->admin('B');
        $this->actingAs($a)->post('/admin/directory/access', ['device_id' => $device->id, 'account' => 'alice', 'minutes' => 30, 'reason' => 'needs it'])->assertRedirect();
        $grant = TempAdminGrant::query()->first();
        $this->actingAs($a)->get('/admin/directory/access')->assertOk()->assertSee('alice')->assertSee('Someone else has to approve');
        $this->actingAs($a)->post('/admin/directory/access/'.$grant->id.'/decide', ['decision' => 'approve'])->assertSessionHasErrors('directory');
        $this->actingAs($b)->post('/admin/directory/access/'.$grant->id.'/decide', ['decision' => 'approve'])->assertRedirect();
        $this->assertSame('approved', $grant->fresh()->status);

        $viewer = $this->grantTenantPermissions(User::factory()->create(), ['directory.view']);
        $this->actingAs($viewer)->get('/admin/directory/access')->assertOk();
        $this->actingAs($viewer)->post('/admin/directory/access', ['device_id' => $device->id, 'account' => 'x', 'minutes' => 30, 'reason' => 'r'])->assertForbidden();
        $this->actingAs($viewer)->post('/admin/directory/access/'.$grant->id.'/decide', ['decision' => 'approve'])->assertForbidden();
    }

    public function test_four_eyes_can_be_relaxed_only_by_a_platform_admin(): void
    {
        $tenantAdmin = $this->admin('TenantAdmin');
        $this->actingAs($tenantAdmin)->post('/admin/directory/sources/policy', ['four_eyes' => '0', 'max_minutes' => 60, 'rotate_after_reveal_minutes' => 10])->assertRedirect();
        $this->assertTrue(app(IdentitySettings::class)->bool('identity.access.four_eyes'));
        $this->assertSame(60, app(IdentitySettings::class)->int('identity.access.max_minutes'));

        $perm = Permission::query()->firstOrCreate(['slug' => 'platform.admin'], ['name' => 'platform.admin']);
        $role = Role::query()->create(['id' => (string) Str::uuid(), 'slug' => 'platform-admin', 'name' => 'Platform admin', 'tenant_id' => null]);
        $role->permissions()->attach($perm->id);
        $platform = $this->admin('Platform');
        $platform->roles()->attach($role->id);
        $this->actingAs($platform)->post('/admin/directory/sources/policy', ['max_minutes' => 60, 'rotate_after_reveal_minutes' => 10])->assertRedirect();
        $this->assertFalse(app(IdentitySettings::class)->bool('identity.access.four_eyes'));
    }
}
