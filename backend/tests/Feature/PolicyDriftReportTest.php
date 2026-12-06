<?php

namespace Tests\Feature;

use App\Models\ComplianceResult;
use App\Models\Policy;
use App\Models\PolicyVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** F15: the agent's drift check reports through compliance-report; the device page shows what was set back and what is in conflict. */
class PolicyDriftReportTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_a_drift_report_is_stored_and_shown_on_the_device_page(): void
    {
        $device = $this->makeDevice();
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Lab', 'slug' => 'lab-'.Str::random(4), 'category' => 'security', 'status' => 'active']);
        $version = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => 'active']);

        $this->postJson('/api/v1/device/compliance-report', [
            'device_id' => $device->id,
            'results' => [[
                'policy_version_id' => $version->id, 'status' => 'non_compliant', 'checked_at' => now()->toIso8601String(),
                'details' => [
                    'source' => 'drift_monitor', 'checked_rules' => 3,
                    'drifted' => [['index' => 0, 'type' => 'registry', 'message' => 'registry value mismatch'], ['index' => 2, 'type' => 'registry', 'message' => 'registry value mismatch']],
                    'repaired' => [['index' => 0, 'type' => 'registry', 'message' => 'registry value matches']],
                    'still_drifted' => [],
                    'conflicts' => [['index' => 2, 'type' => 'registry', 'message' => 'registry value mismatch']],
                ],
            ]],
        ])->assertOk();

        $row = ComplianceResult::query()->sole();
        $this->assertSame('drift_monitor', $row->details['source']);

        $html = (string) $this->actingAs($this->makeSuperAdmin())->get(route('admin.devices.show', $device->id))->assertOk()->getContent();
        $this->assertStringContainsString('data-drift-report', $html);
        $this->assertStringContainsString('1 setting(s) set back', $html);
        $this->assertStringContainsString('1 in conflict with another policy', $html);
    }
}
