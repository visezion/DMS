<?php

namespace Tests\Feature;

use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Services\Jobs\JobHousekeeping;
use App\Services\Jobs\PrivilegedJobApproval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Raw command jobs (run_command) run as SYSTEM: confirmed with the admin's own password (queued at once), otherwise held until one admin confirms exactly that job. */
class PrivilegedCommandJobTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function webJob(string $script = 'whoami', array $over = []): \Illuminate\Testing\TestResponse
    {
        $device = $over['device'] ?? $this->makeDevice();

        return $this->post(route('admin.jobs.create'), array_merge([
            'job_type' => 'run_command', 'target_type' => 'device', 'target_id' => $device->id,
            'payload_json' => json_encode(['script' => $script]), 'approval_reason' => 'Collect diagnostics for ticket 4711', 'confirm_password' => 'password',
        ], array_diff_key($over, ['device' => 1])));
    }

    private function commands($device): array
    {
        return collect($this->postCheckin($device)->assertOk()->json('commands') ?? [])->pluck('envelope.type')->all();
    }

    public function test_writing_a_command_job_needs_the_permission_a_reason_and_the_password(): void
    {
        $this->actingAs($this->makeUser(['jobs.read', 'jobs.write']));
        $this->webJob()->assertSessionHasErrors('job');
        $this->actingAs($this->makeUser(['jobs.read', 'jobs.write', 'policies.privileged_execute']));
        $this->webJob('whoami', ['approval_reason' => 'x'])->assertSessionHasErrors('approval_reason');
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_a_wrong_password_creates_nothing_and_is_audited(): void
    {
        $this->actingAs($this->makeUser(['jobs.read', 'jobs.write', 'policies.privileged_execute']));
        $this->webJob('whoami', ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->webJob('whoami', ['confirm_password' => ''])->assertSessionHasErrors('confirm_password');
        $this->assertSame(0, DmsJob::query()->count());
        $this->assertSame(0, ApprovalRequest::query()->count());
        $this->assertTrue(AuditLog::query()->where('action', 'job.privileged.denied')->exists());
    }

    public function test_the_right_password_queues_the_command_job_at_once_in_the_admins_name(): void
    {
        $author = $this->makeUser(['jobs.read', 'jobs.write', 'policies.privileged_execute']);
        $bystander = $this->makeUser(['jobs.read', 'jobs.write']);
        $device = $this->makeDevice();

        $this->actingAs($author);
        $this->webJob('net user admin Secret123! /add; whoami', ['device' => $device])->assertSessionHasNoErrors();
        $job = DmsJob::query()->firstOrFail();
        $this->assertSame('queued', $job->status);
        $approval = ApprovalRequest::query()->where('request_type', PrivilegedJobApproval::REQUEST_TYPE)->firstOrFail();
        $this->assertSame('approved', $approval->status);
        $this->assertSame($author->id, (int) $approval->decided_by);
        $this->assertTrue(app(PrivilegedJobApproval::class)->dispatchable($job));
        $this->assertSame(['run_command'], $this->commands($device));

        $this->actingAs($author)->get(route('admin.jobs.show', $job->id))->assertOk()->assertSee('data-job-approval="approved"', false)->assertDontSee('Secret123!');
        $this->actingAs($bystander)->get(route('admin.jobs.show', $job->id))->assertOk()->assertDontSee('data-job-decide', false);

        $audit = AuditLog::query()->whereIn('action', ['job.create.web', 'job.privileged.confirmed', 'job.privileged.approved'])->get();
        $this->assertCount(3, $audit);
        $this->assertStringNotContainsString('Secret123!', $audit->toJson());
    }

    public function test_a_job_changed_after_approval_is_not_delivered(): void
    {
        $device = $this->makeDevice();
        $this->actingAs($this->makeUser(['jobs.read', 'jobs.write', 'policies.privileged_execute']));
        $this->webJob('whoami', ['device' => $device]);
        $job = DmsJob::query()->firstOrFail();
        $this->assertSame('queued', $job->status);

        $job->forceFill(['payload' => ['script' => 'format c:', 'run_as' => 'system']])->save();
        $this->assertSame([], $this->commands($device));
    }

    public function test_command_jobs_from_any_other_path_stay_held_until_one_admin_confirms_with_their_password(): void
    {
        $device = $this->makeDevice();
        // For example a rollback of a remediation, automation or AI, or anything else that creates the job directly.
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'run_command', 'status' => 'queued', 'priority' => 100,
            'payload' => ['script' => 'echo rollback'], 'target_type' => 'device', 'target_id' => $device->id]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);
        $this->assertSame(PrivilegedJobApproval::STATUS, $job->fresh()->status);
        $this->assertSame([], $this->commands($device));

        $admin = $this->makeUser(['jobs.read', 'jobs.write', 'policies.privileged_execute']);
        $this->actingAs($admin)->get(route('admin.jobs.show', $job->id))->assertOk()->assertSee('data-job-decide', false);
        // Wrong password and no password: nothing changes.
        $this->actingAs($admin)->post(route('admin.jobs.approval.decide', $job->id), ['decision' => 'approve', 'reason' => 'rollback checked', 'confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->actingAs($admin)->post(route('admin.jobs.approval.decide', $job->id), ['decision' => 'approve', 'reason' => 'rollback checked'])->assertSessionHasErrors('confirm_password');
        $this->assertSame(PrivilegedJobApproval::STATUS, $job->fresh()->status);
        $this->assertSame([], $this->commands($device));
        // Someone without the permission cannot.
        $this->actingAs($this->makeUser(['jobs.read', 'jobs.write']))->post(route('admin.jobs.approval.decide', $job->id), ['decision' => 'approve', 'reason' => 'not allowed', 'confirm_password' => 'password'])->assertForbidden();

        $this->actingAs($admin)->post(route('admin.jobs.approval.decide', $job->id), ['decision' => 'approve', 'reason' => 'rollback checked', 'confirm_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('queued', $job->fresh()->status);
        $this->assertSame(['run_command'], $this->commands($device));
    }

    public function test_a_pending_request_from_before_can_be_approved_by_the_requester_with_the_password(): void
    {
        $device = $this->makeDevice();
        $admin = $this->makeUser(['jobs.read', 'jobs.write', 'policies.privileged_execute']);
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'run_command', 'status' => 'queued', 'priority' => 100,
            'payload' => ['script' => 'echo old'], 'target_type' => 'device', 'target_id' => $device->id, 'created_by' => $admin->id]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);
        $pending = ApprovalRequest::query()->create(['request_type' => PrivilegedJobApproval::REQUEST_TYPE, 'request_ref_id' => $job->id, 'risk_level' => 'high',
            'reason' => 'asked earlier', 'requested_by' => $admin->id, 'required_role' => 'policies.privileged_execute', 'status' => 'pending',
            'expires_at' => now()->addHours(5), 'content_sha256' => PrivilegedJobApproval::contentHash($job)]);

        $this->actingAs($admin)->post(route('admin.jobs.approval.decide', $job->id), ['decision' => 'approve', 'reason' => 'my own request', 'confirm_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('queued', $job->fresh()->status);
        $this->assertSame('approved', $pending->fresh()->status);
        $this->assertSame(1, ApprovalRequest::query()->count());
        $this->assertSame(['run_command'], $this->commands($device));
    }

    public function test_refusing_cancels_the_job_and_its_runs(): void
    {
        $device = $this->makeDevice();
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'run_command', 'status' => 'queued', 'priority' => 100,
            'payload' => ['script' => 'echo x'], 'target_type' => 'device', 'target_id' => $device->id]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);
        $this->actingAs($this->makeUser(['jobs.read', 'policies.privileged_execute']))
            ->post(route('admin.jobs.approval.decide', $job->id), ['decision' => 'reject', 'reason' => 'use a policy instead'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $job->fresh()->status);
        $this->assertSame('cancelled', JobRun::query()->where('job_id', $job->id)->value('status'));
        $this->assertTrue(AuditLog::query()->where('action', 'job.privileged.rejected')->exists());
    }

    public function test_a_rerun_is_held_again(): void
    {
        $this->actingAs($this->makeUser(['jobs.read', 'jobs.write', 'policies.privileged_execute']));
        $this->webJob();
        $source = DmsJob::query()->firstOrFail();
        $this->post(route('admin.jobs.rerun', $source->id))->assertSessionHas('status');
        $copy = DmsJob::query()->where('id', '!=', $source->id)->firstOrFail();
        $this->assertSame(PrivilegedJobApproval::STATUS, $copy->status);
    }

    public function test_held_jobs_nobody_confirms_expire_with_their_runs(): void
    {
        $device = $this->makeDevice();
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'run_command', 'status' => 'queued', 'priority' => 100,
            'payload' => ['script' => 'echo x'], 'target_type' => 'device', 'target_id' => $device->id]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);
        $this->travel(25)->hours();
        $counts = app(JobHousekeeping::class)->sweep();
        $this->assertSame(1, $counts['approval_expired']);
        $this->assertSame('expired', $job->fresh()->status);
        $this->assertSame('expired', JobRun::query()->where('job_id', $job->id)->value('status'));
    }

    public function test_the_api_with_a_password_queues_at_once_and_without_one_holds_the_job(): void
    {
        $device = $this->makeDevice();
        $plain = $this->bearer($this->makeUser(['jobs.read', 'jobs.write']));
        $body = ['job_type' => 'run_command', 'payload' => ['script' => 'whoami'], 'target_type' => 'device', 'target_id' => $device->id];
        $this->postJson('/api/v1/admin/jobs', $body, $plain)->assertStatus(403)->assertJsonPath('code', 'privileged_permission_required');
        $author = $this->bearer($this->makeUser(['jobs.read', 'jobs.write', 'policies.privileged_execute']));
        $this->postJson('/api/v1/admin/jobs', $body + ['confirm_password' => 'password'], $author)->assertStatus(422)->assertJsonPath('code', 'reason_required');
        $this->postJson('/api/v1/admin/jobs', $body + ['confirm_password' => 'wrong', 'reason' => 'diagnostics for ticket 4711'], $author)->assertStatus(422)->assertJsonValidationErrors('confirm_password');
        $this->assertSame(0, DmsJob::query()->count());

        $queued = $this->postJson('/api/v1/admin/jobs', $body + ['confirm_password' => 'password', 'reason' => 'diagnostics for ticket 4711'], $author)->assertStatus(201);
        $this->assertSame('queued', $queued->json('status'));
        $this->assertTrue(app(PrivilegedJobApproval::class)->dispatchable(DmsJob::query()->findOrFail($queued->json('id'))));

        $held = $this->postJson('/api/v1/admin/jobs', $body, $author)->assertStatus(201);
        $this->assertSame(PrivilegedJobApproval::STATUS, $held->json('status'));
        $jobId = $held->json('id');
        $this->postJson('/api/v1/admin/jobs/'.$jobId.'/decide', ['decision' => 'approve', 'reason' => 'checked'], $author)->assertStatus(422);
        $this->postJson('/api/v1/admin/jobs/'.$jobId.'/decide', ['decision' => 'approve', 'reason' => 'checked', 'confirm_password' => 'wrong'], $author)->assertStatus(422);
        $this->postJson('/api/v1/admin/jobs/'.$jobId.'/decide', ['decision' => 'approve', 'reason' => 'no permission', 'confirm_password' => 'password'], $plain)->assertStatus(403);
        $this->assertSame(PrivilegedJobApproval::STATUS, DmsJob::query()->findOrFail($jobId)->status);
        $this->postJson('/api/v1/admin/jobs/'.$jobId.'/decide', ['decision' => 'approve', 'reason' => 'checked', 'confirm_password' => 'password'], $author)
            ->assertOk()->assertJsonPath('job_status', 'queued');
    }

    public function test_the_job_page_is_fully_turkish(): void
    {
        $this->actingAs($this->makeUser(['jobs.read', 'jobs.write', 'policies.privileged_execute']));
        $this->webJob();
        $job = DmsJob::query()->firstOrFail();
        $html = (string) $this->get(route('admin.jobs.show', $job->id))->assertOk()->getContent();
        $missing = array_filter(app(\App\Support\UiTextLocalizer::class)->untranslated($html, 'tr', ['DMS', 'SYSTEM']),
            fn ($p) => str_contains($p, 'second person') || str_contains($p, 'masked') || str_contains($p, 'Reason given') || str_contains($p, 'approve') || str_contains($p, 'decide'));
        $this->assertSame([], array_values($missing));
    }
}
