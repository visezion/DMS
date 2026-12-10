<?php

namespace Tests\Feature\Api;

use App\Jobs\BuildDeviceIntelligenceJob;
use App\Models\Device;
use App\Models\DeviceHealthScore;
use App\Models\DeviceHealthSnapshot;
use App\Models\DeviceRiskScore;
use App\Models\FeatureSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Endpoint-intelligence history must not grow without limit: raw payload only on the newest snapshot, daily retention. */
class IntelligenceHistoryRetentionTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_newest_snapshot_keeps_the_raw_payload(): void
    {
        $device = $this->createDevice('RAW-PC');

        BuildDeviceIntelligenceJob::dispatchSync($device->id);
        $this->travel(2)->minutes();
        BuildDeviceIntelligenceJob::dispatchSync($device->id);
        $this->travel(2)->minutes();
        BuildDeviceIntelligenceJob::dispatchSync($device->id);

        $snapshots = DeviceHealthSnapshot::query()->where('device_id', $device->id)->orderBy('created_at')->orderBy('snapshot_at')->get();
        $this->assertCount(3, $snapshots);
        $this->assertSame(1, $snapshots->filter(fn (DeviceHealthSnapshot $s) => $s->raw_payload !== null)->count());

        $newest = DeviceHealthSnapshot::query()->where('device_id', $device->id)->orderByDesc('snapshot_at')->orderByDesc('created_at')->first();
        $this->assertNotNull($newest->raw_payload);
        $this->assertSame('RAW-PC', data_get($newest->raw_payload, 'identity.hostname'));
        $this->assertTrue($snapshots->every(fn (DeviceHealthSnapshot $s) => is_array($s->metrics) && $s->metrics !== []));
    }

    public function test_incident_timeline_gets_a_new_version_only_when_the_story_changes(): void
    {
        $device = $this->createDevice('INCIDENT-PC');
        \App\Models\ThreatFinding::query()->create([
            'id' => (string) Str::uuid(), 'device_id' => $device->id, 'fingerprint' => 'manual-test', 'finding_type' => 'defender_disabled',
            'severity' => 'high', 'confidence' => 0.9, 'evidence' => ['summary' => 'Defender is off'], 'status' => 'open',
            'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
        $correlation = app(\App\Domain\Correlation\IncidentCorrelationService::class);

        $incident = $correlation->correlate($device);
        $correlation->correlate($device);
        $correlation->correlate($device);
        $this->assertSame(1, \App\Models\IncidentTimeline::query()->where('incident_id', $incident->id)->count());

        \App\Models\ThreatFinding::query()->where('device_id', $device->id)->update(['severity' => 'critical']);
        $correlation->correlate($device);
        $this->assertSame([1, 2], \App\Models\IncidentTimeline::query()->where('incident_id', $incident->id)->orderBy('version')->pluck('version')->all());
    }

    public function test_prune_deletes_old_history_but_keeps_recent_rows_and_the_newest_row_of_each_pc(): void
    {
        $active = $this->createDevice('ACTIVE-PC');
        $gone = $this->createDevice('GONE-PC');

        $oldActive = $this->history($active, now()->subDays(40));
        $recentActive = $this->history($active, now()->subDays(2));
        $goneOlder = $this->history($gone, now()->subDays(90));
        $goneNewest = $this->history($gone, now()->subDays(60));

        $this->artisan('dms:intelligence:prune')->assertSuccessful();

        foreach ([DeviceHealthSnapshot::class, DeviceHealthScore::class, DeviceRiskScore::class, FeatureSnapshot::class] as $i => $model) {
            $ids = $model::query()->pluck('id')->all();
            $this->assertNotContains($oldActive[$i], $ids, $model.': old row of an active PC is deleted');
            $this->assertContains($recentActive[$i], $ids, $model.': recent row is kept');
            $this->assertNotContains($goneOlder[$i], $ids, $model.': older row of a silent PC is deleted');
            $this->assertContains($goneNewest[$i], $ids, $model.': newest row of a silent PC is kept');
        }
    }

    public function test_prune_trims_raw_payloads_of_pcs_that_stopped_checking_in(): void
    {
        $silent = $this->createDevice('SILENT-PC');
        $older = $this->history($silent, now()->subDays(5));
        $newest = $this->history($silent, now()->subDays(4));
        DeviceHealthSnapshot::query()->whereKey([$older[0], $newest[0]])->update(['raw_payload' => json_encode(['identity' => ['hostname' => 'SILENT-PC']])]);

        $this->artisan('dms:intelligence:prune')->assertSuccessful();

        $this->assertNull(DeviceHealthSnapshot::query()->find($older[0])->raw_payload);
        $this->assertSame('SILENT-PC', data_get(DeviceHealthSnapshot::query()->find($newest[0])->raw_payload, 'identity.hostname'));
        $this->assertSame(['cpu_usage_percent' => 10], DeviceHealthSnapshot::query()->find($older[0])->metrics);
    }

    public function test_days_option_and_setting_control_the_retention(): void
    {
        $device = $this->createDevice('DAYS-PC');
        $tenDaysOld = $this->history($device, now()->subDays(10));
        $this->history($device, now()->subDay());

        config()->set('services.endpoint_intelligence.history_retention_days', 30);
        $this->artisan('dms:intelligence:prune')->assertSuccessful();
        $this->assertTrue(DeviceHealthScore::query()->whereKey($tenDaysOld[1])->exists());

        $this->artisan('dms:intelligence:prune', ['--days' => 7])->assertSuccessful();
        $this->assertFalse(DeviceHealthScore::query()->whereKey($tenDaysOld[1])->exists());
    }

    public function test_prune_is_scheduled_daily(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('dms:intelligence:prune')->assertSuccessful();
    }

    private function createDevice(string $hostname): Device
    {
        return Device::query()->create([
            'id' => (string) Str::uuid(),
            'hostname' => $hostname,
            'os_name' => 'Windows 11 Pro',
            'os_version' => '24H2',
            'agent_version' => '2.0.0',
            'status' => 'online',
            'last_seen_at' => now(),
            'tags' => [],
        ]);
    }

    /** @return array{0:string,1:string,2:string,3:string} snapshot, health score, risk score, feature snapshot ids */
    private function history(Device $device, \DateTimeInterface $at): array
    {
        $snapshot = DeviceHealthSnapshot::query()->create([
            'id' => (string) Str::uuid(), 'device_id' => $device->id, 'snapshot_at' => $at,
            'metrics' => ['cpu_usage_percent' => 10], 'raw_payload' => [], 'created_at' => $at, 'updated_at' => $at,
        ]);
        $health = DeviceHealthScore::query()->create([
            'id' => (string) Str::uuid(), 'device_id' => $device->id, 'snapshot_id' => $snapshot->id, 'score' => 90, 'band' => 'healthy',
            'predicted_failure_risk' => 10, 'component_scores' => [], 'contributors' => [], 'scored_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
        $risk = DeviceRiskScore::query()->create([
            'id' => (string) Str::uuid(), 'device_id' => $device->id, 'score' => 5, 'severity' => 'low',
            'factor_breakdown' => [], 'confidence' => 0.5, 'scored_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
        $feature = FeatureSnapshot::query()->create([
            'id' => (string) Str::uuid(), 'device_id' => $device->id, 'window_start' => $at, 'window_end' => $at,
            'features' => [], 'labels' => [], 'created_at' => $at, 'updated_at' => $at,
        ]);

        return [$snapshot->id, $health->id, $risk->id, $feature->id];
    }
}
