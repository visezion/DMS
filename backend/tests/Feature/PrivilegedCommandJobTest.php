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

/** Raw command jobs (run_command) run as SYSTEM: held until a second person approves exactly that job. */
class PrivilegedCommandJobTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function webJob(string $script = 'whoami', array $over = []): \Illuminate\Testing\TestResponse
    {
        $device = $over['device'] ?? $this->makeDevice();

        return $this->post(route('admin.jobs.create'), array_merge([
            'job_type' => 'run_command', 'target_type' => 'device', 'target_id' => $device->id,
            'payload_json' => json_encode(['script' => $script]), 'approval_reason' => 'Collect diagnostics for ticket 4711',
        ], array_diff_key($over, ['device' => 1])));
    }

    private function commands($device): array
    {
        return collect($this->postCheckin($device)->assertOk()->json('commands') ?? [])->pluck('envelope.type')->all();
    }

    public function test_writing_a_command_job_needs_the_permission_and_a_reason(): void
    {
        $this->actingAs($this->makeUser(['jobs.read', 'jobs.write']));
        $this->webJob()->assertSessionHasErrors('job');
        $this->actingAs($this->makeUser(['jobs.read', 'jobs.write', 'policies.privileged_execute']));
        $this->webJob('whoami', ['approval_reason' => 'x'])->assertSessionHasErrors('approval_reason');
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_a_command_job_is_held_until_a_second_person_approves_it(): void
    {
        $author = $this->makeUser(['jobs.read', 'jobs.write', 'policies.privileged_execute']);
        $approver = $this->makeUser(['jobs.read', 'policies.privileged_execute']);
        $bystander = $this->makeUser(['jobs.read', 'jobs.write']);
        $device = $this->makeDevice();

        $this->actingAs($author);
        $this->webJob('net user admin Secret123! /add; whoami', ['device' => $device])->assertRedirect();
        $job = DmsJob::query()->firstOrFail();
        $this->assertSame(PrivilegedJobApproval::STATUS, $job->status);
        $this->assertSame('pending', ApprovalRequest::query()->where('request_type', PrivilegedJobApproval::REQUEST_TYPE)->value('status'));
        $this->assertSame([], $this->commands($device), 'a held job is never handed out');

        // The page shows the masked script and the decision form only to someone who may decide.
        $this->actingAs($author)->get(route('admin.jobs.show', $job->id))->assertOk()->assertSee('data-job-approval="pending"', false)->assertDontSee('Secret123!');
        $this->actingAs($bystander)->get(route('admin.jobs.show', $job->id))->assertOk()->assertDontSee('data-job-decide', false);

        // Not the author, not someone without the permission.
        $this->actingAs($author)->post(route('admin.jobs.approval.decide', $job->id), ['decision' => 'approve', 'reason' => 'my own job'])->assertSessionHasErrors('approval');
        $this->actingAs($bystander)->post(route('admin.jobs.approval.decide', $job->id), ['decision' => 'approve', 'reason' => 'not allowed'])->assertForbidden();
        $this->assertSame(PrivilegedJobApproval::STATUS, $job->fresh()->status);

        $this->actingAs($approver)->post(route('admin.jobs.approval.decide', $job->id), ['decision' => 'approve', 'reason' => 'checked the ticket'])->assertSessionHasNoErrors();
        $this->assertSame('queued', $job->fresh()->status);
        $this->assertSame(['run_command'], $this->commands($device));

        $audit = AuditLog::query()->whereIn('action', ['job.create.web', 'job.privileged.approval_requested', 'job.privileged.approved'])->get();
        $this->assertCount(3, $audit);
        $this->assertStringNotContainsString('Secret123!', $audit->toJson());
    }

    public function test_a_job_changed_after_approval_is_not_delivered(): void
    {
        $device = $this->makeDevice();
        $this->actingAs($this->makeUser(['jobs.read', 'jobs.write', 'policies.privileged_execute']));
        $this->webJob('whoami', ['device' => $device]);
        $job = DmsJob::query()->firstOrFail();
        $this->actingAs($this->makeUser(['jobs.read', 'policies.privileged_execute']))
            ->post(route('admin.jobs.approval.decide', $job->id), ['decision' => 'approve', 'reason' => 'fine to run'])->assertSessionHasNoErrors();

        $job->forceFill(['payload' => ['script' => 'format c:', 'run_as' => 'system']])->save();
        $this->assertSame([], $this->commands($device));
    }

    public function test_refusing_cancels_the_job_and_its_runs(): void
    {
        $this->actingAs($this->makeUser(['jobs.read', 'jobs.write', 'policies.privileged_execute']));
        $this->webJob();
        $job = DmsJob::query()->firstOrFail();
        $this->actingAs($this->makeUser(['jobs.read', 'policies.privileged_execute']))
            ->post(route('admin.jobs.approval.decide', $job->id), ['decision' => 'reject', 'reason' => 'use a policy instead'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $job->fresh()->status);
        $this->assertSame('cancelled', JobRun::query()->where('job_id', $job->id)->value('status'));
        $this->assertTrue(AuditLog::query()->where('action', 'job.privileged.rejected')->exists());
    }

    public function test_command_jobs_from_any_other_path_are_held_too_and_can_be_asked_for_from_the_job_page(): void
    {
        $device = $this->makeDevice();
        // For example a rollback of a remediation, or anything else that creates the job directly.
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'run_command', 'status' => 'queued', 'priority' => 100,
            'payload' => ['script' => 'echo rollback'], 'target_type' => 'device', 'target_id' => $device->id]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);
        $this->assertSame(PrivilegedJobApproval::STATUS, $job->fresh()->status);
        $this->assertSame([], $this->commands($device));

        $asker = $this->makeUser(['jobs.read', 'jobs.write', 'policies.privileged_execute']);
        $this->actingAs($asker)->get(route('admin.jobs.show', $job->id))->assertOk()->assertSee('data-job-request', false);
        $this->actingAs($asker)->post(route('admin.jobs.approval.request', $job->id), ['reason' => 'roll back the failed change'])->assertSessionHasNoErrors();
        $this->actingAs($asker)->post(route('admin.jobs.approval.decide', $job->id), ['decision' => 'approve', 'reason' => 'asked it myself'])->assertSessionHasErrors('approval');
        $this->actingAs($this->makeUser(['jobs.read', 'policies.privileged_execute']))
            ->post(route('admin.jobs.approval.decide', $job->id), ['decision' => 'approve', 'reason' => 'rollback checked'])->assertSessionHasNoErrors();
        $this->assertSame(['run_command'], $this->commands($device));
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

    public function test_requests_nobody_decides_expire_with_the_job(): void
    {
        $this->actingAs($this->makeUser(['jobs.read', 'jobs.write', 'policies.privileged_execute']));
        $this->webJob();
        $job = DmsJob::query()->firstOrFail();
        $this->travel(25)->hours();
        $counts = app(JobHousekeeping::class)->sweep();
        $this->assertSame(1, $counts['approval_expired']);
        $this->assertSame('expired', $job->fresh()->status);
        $this->assertSame('expired', JobRun::query()->where('job_id', $job->id)->value('status'));
        $this->assertSame('expired', ApprovalRequest::query()->where('request_ref_id', $job->id)->value('status'));
    }

    public function test_the_api_needs_a_reason_and_the_permission_and_has_a_decision_endpoint(): void
    {
        $device = $this->makeDevice();
        $plain = $this->bearer($this->makeUser(['jobs.read', 'jobs.write']));
        $body = ['job_type' => 'run_command', 'payload' => ['script' => 'whoami'], 'target_type' => 'device', 'target_id' => $device->id];
        $this->postJson('/api/v1/admin/jobs', $body, $plain)->assertStatus(403)->assertJsonPath('code', 'privileged_permission_required');
        $author = $this->bearer($this->makeUser(['jobs.read', 'jobs.write', 'policies.privileged_execute']));
        $this->postJson('/api/v1/admin/jobs', $body, $author)->assertStatus(422)->assertJsonPath('code', 'reason_required');
        $created = $this->postJson('/api/v1/admin/jobs', $body + ['reason' => 'diagnostics for ticket 4711'], $author)->assertStatus(201);
        $this->assertSame(PrivilegedJobApproval::STATUS, $created->json('status'));
        $jobId = $created->json('id');

        $this->postJson('/api/v1/admin/jobs/'.$jobId.'/decide', ['decision' => 'approve', 'reason' => 'my own job'], $author)->assertStatus(409);
        $this->postJson('/api/v1/admin/jobs/'.$jobId.'/decide', ['decision' => 'approve', 'reason' => 'no permission'], $plain)->assertStatus(403);
        $other = $this->bearer($this->makeUser(['jobs.read', 'policies.privileged_execute']));
        $this->postJson('/api/v1/admin/jobs/'.$jobId.'/decide', ['decision' => 'approve', 'reason' => 'checked'], $other)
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
