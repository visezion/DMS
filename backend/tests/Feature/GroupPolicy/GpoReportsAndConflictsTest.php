<?php

namespace Tests\Feature\GroupPolicy;

use App\Models\DmsJob;
use App\Models\GroupPolicy\GpoDeviceReport;
use App\Models\GroupPolicy\GpoDeviceReportGpo;
use App\Models\GroupPolicy\GpoSettingsCache;
use App\Models\JobRun;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Services\GroupPolicy\GpoJobs;
use App\Services\GroupPolicy\GpoResultIngestor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\GroupPolicyFixtures;
use Tests\TestCase;

/** PC reports through the agent, and warnings where a GPO and a DMS policy set the same registry value. */
class GpoReportsAndConflictsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use GroupPolicyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGroupPolicy();
        $this->sambaConnection();
    }

    private function domainPc(string $agent = '1.7.9', ?bool $joined = true): \App\Models\Device
    {
        $device = $this->makeDevice(['hostname' => 'LAB-PC01', 'agent_version' => $agent]);
        $device->forceFill(['tags' => ['inventory' => ['device_identity' => ['domain_joined' => $joined]]]])->save();

        return $device->fresh();
    }

    public function test_refresh_and_report_jobs_are_queued_with_boolean_payloads(): void
    {
        $device = $this->domainPc();
        $this->actingAs($this->makeSuperAdmin());
        $this->post(route('admin.gpo.devices.refresh', $device->id))->assertSessionHasNoErrors();
        $this->post(route('admin.gpo.devices.report', $device->id))->assertSessionHasNoErrors();
        $jobs = DmsJob::query()->orderBy('created_at')->get();
        $this->assertSame(['gpo_refresh', 'gpo_report'], $jobs->pluck('job_type')->all());
        $this->assertSame(['report_after' => true, 'include_user' => true], $jobs[0]->payload);
        $this->assertSame(['include_user' => true], $jobs[1]->payload);
        $this->assertTrue(GpoJobs::disablesAutoRetry('gpo_refresh'));
        $this->assertFalse(GpoJobs::disablesAutoRetry('gpo_report'));
    }

    public function test_old_agents_and_workgroup_pcs_are_refused_with_a_reason(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $old = $this->domainPc('1.7.8');
        $this->post(route('admin.gpo.devices.report', $old->id))->assertSessionHasErrors('gpo');
        $old->delete();
        $workgroup = $this->domainPc('1.7.9', false);
        $this->post(route('admin.gpo.devices.report', $workgroup->id))->assertSessionHasErrors('gpo');
        $this->assertSame(0, DmsJob::query()->count());
    }

    public function test_bulk_jobs_for_an_ou_reach_its_enrolled_pcs(): void
    {
        $this->domainPc();
        $this->actingAs($this->makeSuperAdmin());
        $this->post(route('admin.gpo.containers.jobs'), ['dn' => 'OU=Lab,'.self::BASE, 'type' => 'report'])->assertSessionHasNoErrors();
        $this->assertSame(1, DmsJob::query()->where('job_type', 'gpo_report')->count());
    }

    private function report(): array
    {
        return [
            'schema' => 1, 'collected_at' => '2026-12-04T15:00:00Z', 'domain_joined' => true,
            'computer' => [
                'account' => 'DMSLAB\\LAB-PC01$', 'som' => 'OU=Lab,'.self::BASE, 'site' => 'Default-First-Site-Name', 'last_refresh_at' => '2026-12-04T14:58:00Z', 'slow_link' => false,
                'applied' => [['guid' => strtolower(self::LAB_GPO), 'name' => 'Students - Lab lockdown', 'link_som' => 'dmslab.example/Lab', 'link_order' => 1, 'enforced' => true], ['guid' => null, 'name' => 'Local Group Policy']],
                'denied' => [['guid' => self::DCP, 'name' => 'Default Domain Controllers Policy', 'reason' => 'security', 'link_som' => 'dmslab.example/Domain Controllers']],
                'extensions' => [['name' => 'Registry', 'status' => 'error', 'error_code' => 5]], 'errors' => ['Registry failed: 5'],
            ],
            'user' => ['account' => 'DMSLAB\\testuser3', 'applied' => [['guid' => self::LAB_GPO, 'name' => 'Students - Lab lockdown']], 'denied' => [], 'errors' => []],
            'user_skipped_reason' => null,
        ];
    }

    public function test_a_report_is_stored_and_shown_on_the_device_and_the_gpo(): void
    {
        $device = $this->domainPc();
        $job = app(GpoJobs::class)->queueReport($device, null);
        app(GpoResultIngestor::class)->ingestJobResult($device, $job, $this->report());

        $report = GpoDeviceReport::query()->sole();
        $this->assertSame(['DMSLAB\\testuser3', 1], [$report->user_account, $report->error_count]);
        $this->assertSame(3, GpoDeviceReportGpo::query()->where('state', 'applied')->count());
        $this->assertSame(self::LAB_GPO, GpoDeviceReportGpo::query()->where('scope', 'computer')->where('state', 'applied')->whereNotNull('gpo_guid')->value('gpo_guid'));

        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.gpo.device', $device->id))->assertOk()->assertSee('data-gpo-applied="'.self::LAB_GPO.'"', false)->assertSee('not allowed for this computer or user');
        $this->get(route('admin.devices.show', $device->id))->assertOk()->assertSee('data-gpo-device-card', false);
        $this->get(route('admin.gpo.show', trim(self::LAB_GPO, '{}')).'?tab=pcs')->assertOk()->assertSee('LAB-PC01');
        // One PC, applied in both its computer and user part: counted once.
        $this->get(route('admin.gpo.index'))->assertOk()->assertSee('1 PC(s)', false);
    }

    public function test_report_times_in_utc_are_stored_in_the_organisation_time_zone(): void
    {
        config(['app.timezone' => 'Europe/Bucharest']);
        date_default_timezone_set('Europe/Bucharest');
        try {
            $device = $this->domainPc();
            $job = app(GpoJobs::class)->queueReport($device, null);
            $result = $this->report();
            $result['computer']['last_refresh_at'] = '2026-12-04T14:58:00'; // gpresult: UTC without a "Z"
            app(GpoResultIngestor::class)->ingestJobResult($device, $job, $result);
            $report = GpoDeviceReport::query()->sole();
            $this->assertSame('2026-12-04 17:00:00', $report->collected_at->format('Y-m-d H:i:s'));
            $this->assertSame('2026-12-04 16:58:00', $report->last_refresh_at->format('Y-m-d H:i:s'));
        } finally {
            date_default_timezone_set('UTC');
        }
    }

    public function test_a_report_for_another_pc_is_ignored(): void
    {
        $device = $this->domainPc();
        $other = $this->makeDevice(['hostname' => 'OTHER']);
        $job = app(GpoJobs::class)->queueReport($device, null);
        app(GpoResultIngestor::class)->ingestJobResult($other, $job, $this->report());
        $this->assertSame(0, GpoDeviceReport::query()->count());
    }

    public function test_results_arrive_through_the_agent_result_endpoint(): void
    {
        $device = $this->domainPc();
        $job = app(GpoJobs::class)->queueReport($device, null);
        $run = JobRun::query()->where('job_id', $job->id)->sole();
        $this->postJson('/api/v1/device/job-result', [
            'device_id' => $device->id, 'job_run_id' => $run->id, 'status' => 'success', 'exit_code' => 0, 'result_payload' => $this->report(),
        ])->assertSuccessful();
        $this->assertSame(1, GpoDeviceReport::query()->count());
    }

    private function dmsPolicy(string $path, string $name, mixed $value, string $status = 'active', ?string $deviceId = null): Policy
    {
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab hardening', 'slug' => 'lab-hardening-'.Str::random(4), 'category' => 'security', 'status' => 'active']);
        $version = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => $status]);
        PolicyRule::query()->create(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'order_index' => 0, 'rule_type' => 'registry', 'rule_config' => ['path' => $path, 'name' => $name, 'type' => 'DWORD', 'value' => $value], 'enforce' => true]);
        DB::table('policy_assignments')->insert(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'target_type' => 'device', 'target_id' => $deviceId ?? (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);

        return $policy;
    }

    private function cacheGpo(array $entries): void
    {
        GpoSettingsCache::query()->create(['connector_instance_id' => \App\Models\ConnectorInstance::query()->value('id'), 'gpo_guid' => self::LAB_GPO, 'entries' => $entries, 'entries_sha256' => 'x', 'version_number' => 65537, 'source' => 'show', 'read_at' => now()]);
    }

    public function test_conflicts_show_on_the_gpo_and_on_the_policy(): void
    {
        $this->cacheGpo([
            ['keyname' => 'Software\\Policies\\Microsoft\\Windows\\OneDrive', 'valuename' => 'DisableFileSyncNGSC', 'class' => 'MACHINE', 'type' => 'REG_DWORD', 'data' => 1],
            ['keyname' => 'Software\\Policies\\Microsoft\\Windows\\System', 'valuename' => 'DisableCMD', 'class' => 'USER', 'type' => 'REG_DWORD', 'data' => 1],
        ]);
        $pc = $this->domainPc();
        $policy = $this->dmsPolicy('HKEY_LOCAL_MACHINE\\SOFTWARE\\Policies\\Microsoft\\Windows\\OneDrive', 'DisableFileSyncNGSC', 0, 'active', $pc->id);
        $this->dmsPolicy('HKLM\\SOFTWARE\\Policies\\Microsoft\\Windows\\System', 'DisableCMD', 1);
        $this->dmsPolicy('HKLM\\SOFTWARE\\Policies\\Microsoft\\Windows\\OneDrive', 'DisableFileSyncNGSC', 1, 'draft');

        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.gpo.show', trim(self::LAB_GPO, '{}')))->assertOk()
            ->assertSee('data-gpo-conflict="different_value"', false)
            ->assertSee('data-gpo-conflict="hive_mismatch"', false)
            ->assertSee('data-conflict-scope="overlap"', false)
            ->assertSee('data-conflict-scope="user"', false);
        $this->get(route('admin.policies.show', $policy->id))->assertOk()->assertSee('data-policy-gpo-conflicts', false);
        $this->get(route('admin.gpo.index'))->assertOk()->assertSee('2 conflict(s)');
    }

    public function test_a_conflict_on_pcs_the_gpo_does_not_reach_is_not_counted(): void
    {
        $this->cacheGpo([['keyname' => 'Software\\Policies\\Microsoft\\Windows\\OneDrive', 'valuename' => 'DisableFileSyncNGSC', 'class' => 'MACHINE', 'type' => 'REG_DWORD', 'data' => 1]]);
        $elsewhere = $this->makeDevice(['hostname' => 'OFFICE-PC9']);
        $policy = $this->dmsPolicy('HKLM\\SOFTWARE\\Policies\\Microsoft\\Windows\\OneDrive', 'DisableFileSyncNGSC', 0, 'active', $elsewhere->id);
        $conflicts = app(\App\Services\GroupPolicy\GpoConflictDetector::class)->forPolicy($policy->id);
        $this->assertSame('no_overlap', $conflicts[0]['scope']);
        $this->assertSame([], app(\App\Services\GroupPolicy\GpoConflictDetector::class)->countsByGpo());
        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.policies.show', $policy->id))->assertOk()->assertSee('data-conflict-scope="no_overlap"', false);
    }

    public function test_two_dms_policies_that_set_a_value_differently_on_the_same_pcs_are_shown(): void
    {
        $pc = $this->domainPc();
        $a = $this->dmsPolicy('HKLM\\SOFTWARE\\Policies\\Lab', 'Wallpaper', 1, 'active', $pc->id);
        $b = $this->dmsPolicy('HKEY_LOCAL_MACHINE\\SOFTWARE\\Policies\\Lab', 'Wallpaper', 2, 'active', $pc->id);
        $this->dmsPolicy('HKLM\\SOFTWARE\\Policies\\Lab', 'Wallpaper', 1, 'active', $pc->id); // agrees with $a
        $c = app(\App\Services\Policies\PolicyConflictDetector::class)->forPolicy($a->id);
        $this->assertCount(1, $c);
        $this->assertSame($b->id, $c[0]['other_policy_id']);
        $this->assertSame(1, $c[0]['overlap']);
        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.policies.show', $a->id))->assertOk()->assertSee('data-dms-conflict="overlap"', false);
    }
}
