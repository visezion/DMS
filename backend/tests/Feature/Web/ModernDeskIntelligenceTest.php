<?php

namespace Tests\Feature\Web;

use App\Models\ApprovalRequest;
use App\Models\CorrelatedIncident;
use App\Models\Device;
use App\Models\DeviceHealthScore;
use App\Models\DeviceHealthSnapshot;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** Modern view, Endpoint Intelligence: the Cortex dial on every page and the decision deck on Approvals, with the classic markup kept underneath. */
class ModernDeskIntelligenceTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    public function test_every_intelligence_page_gets_the_stage_dial_and_keeps_its_classic_card(): void
    {
        $user = $this->grantSuperAdmin(User::factory()->create());

        foreach (['health', 'risk', 'incidents', 'assistant', 'approvals', 'remediation', 'actions', 'autonomy'] as $page) {
            $html = (string) $this->actingAs($user)->withSession(['locale' => 'en'])->get(route('admin.intelligence.'.$page))->assertOk()->getContent();
            $this->assertStringContainsString('mu-only mu-ei', $html, $page);
            $this->assertStringContainsString('data-ei="'.$page.'"', $html, $page);
            $this->assertMatchesRegularExpression('/data-ei-stage="'.$page.'"\s+aria-current="page"/', $html, $page);
            $this->assertStringContainsString('href="'.route('admin.intelligence.approvals').'"', $html, $page);
            // The classic workflow card stays in the page and is hidden only in the modern view.
            $this->assertStringContainsString('data-ei-classic', $html, $page);
            $this->assertStringContainsString('html[data-ui="modern"] [data-ei-classic]', $html, $page);
        }

        foreach (['decisions', 'policies', 'mappings', 'catalog', 'simulate'] as $page) {
            $html = (string) $this->actingAs($user)->get(route('admin.intelligence.autonomous.'.$page))->assertOk()->getContent();
            $this->assertStringContainsString('data-ei="autonomy"', $html, $page);
            $this->assertStringContainsString('aria-label="Autonomous Response sections"', $html, $page);
            $this->assertStringContainsString('href="'.route('admin.intelligence.autonomous.policies').'"', $html, $page);
        }
    }

    public function test_the_dial_only_links_to_stages_the_viewer_may_open(): void
    {
        $user = User::factory()->create();
        $this->grantPermission($user, 'risk.read', 'Risk Reader', 'risk-reader');

        $html = (string) $this->actingAs($user)->get(route('admin.intelligence.risk'))->assertOk()->getContent();

        $this->assertStringContainsString('href="'.route('admin.intelligence.risk').'" data-ei-stage="risk"', $html);
        $this->assertStringNotContainsString('href="'.route('admin.intelligence.approvals').'" data-ei-stage', $html);
        $this->assertStringContainsString('is-locked" data-ei-stage="approvals"', $html);
    }

    public function test_approvals_become_a_deck_with_the_same_decision_routes(): void
    {
        $user = $this->grantSuperAdmin(User::factory()->create());
        $pending = ApprovalRequest::query()->create([
            'id' => (string) Str::uuid(), 'request_type' => 'isolate_device', 'request_ref_id' => 'ref-1', 'risk_level' => 'high',
            'reason' => 'Suspicious process tree', 'status' => 'pending', 'expires_at' => now()->addHour(),
        ]);
        ApprovalRequest::query()->create([
            'id' => (string) Str::uuid(), 'request_type' => 'reboot_device', 'request_ref_id' => 'ref-2', 'risk_level' => 'low',
            'reason' => 'Patch reboot', 'status' => 'approved',
        ]);

        $html = (string) $this->actingAs($user)->withSession(['locale' => 'en'])->get(route('admin.intelligence.approvals'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only mu-ei-ap', $html);
        $this->assertStringContainsString('data-ei-ap-card="'.$pending->id.'"', $html);
        $this->assertStringContainsString("approvalPost('".route('admin.intelligence.approvals.approve', $pending->id)."')", $html);
        $this->assertStringContainsString("approvalPost('".route('admin.intelligence.approvals.reject', $pending->id)."', { note: 'Rejected from approval center.' })", $html);
        $this->assertStringContainsString('X-CSRF-TOKEN', $html);
        $this->assertStringContainsString('Decided', $html);
        // The classic table stays underneath, hidden only in the modern view.
        $this->assertStringContainsString('<table class="ds-table">', $html);
        $this->assertStringContainsString('id="approval-output"', $html);
    }

    public function test_approvals_with_no_requests_show_the_calm_state(): void
    {
        $user = $this->grantSuperAdmin(User::factory()->create());

        $html = (string) $this->actingAs($user)->get(route('admin.intelligence.approvals'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-ei-ap__clear', $html);
        $this->assertStringContainsString('No approval requests yet.', $html);
    }

    public function test_the_device_page_shows_the_score_gauge_and_a_compact_stage_line(): void
    {
        $user = $this->grantSuperAdmin(User::factory()->create());
        $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'EI-MODERN-01', 'os_name' => 'Windows 11 Pro', 'os_version' => '24H2', 'agent_version' => '1.0.0', 'status' => 'online']);
        $snapshot = DeviceHealthSnapshot::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'snapshot_at' => now(), 'metrics' => ['cpu' => 10]]);
        DeviceHealthScore::query()->create(['id' => (string) Str::uuid(), 'device_id' => $device->id, 'snapshot_id' => $snapshot->id, 'score' => 83.0, 'band' => 'healthy', 'predicted_failure_risk' => 5, 'component_scores' => [], 'contributors' => [], 'scored_at' => now()]);
        $incident = CorrelatedIncident::query()->create(['id' => (string) Str::uuid(), 'primary_device_id' => $device->id, 'title' => 'Burst', 'summary' => 's', 'severity' => 'high', 'confidence' => 80, 'status' => 'open', 'opened_at' => now()]);

        $html = (string) $this->actingAs($user)->get(route('admin.intelligence.health.device', $device->id))->assertOk()->getContent();
        $this->assertStringContainsString('data-ei-detail', $html);
        $this->assertStringContainsString('mu-ei__gauge', $html);
        $this->assertStringContainsString('--ei-score: 83', $html);

        foreach ([route('admin.intelligence.executive', $device->id) => 'risk', route('admin.intelligence.telemetry.device', $device->id) => 'health', route('admin.intelligence.incidents.timeline', $incident->id) => 'incidents'] as $url => $key) {
            $detail = (string) $this->actingAs($user)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('data-ei="'.$key.'"', $detail, $url);
            $this->assertStringContainsString('data-ei-detail', $detail, $url);
        }
    }

    public function test_the_pages_are_translated(): void
    {
        $user = $this->grantSuperAdmin(User::factory()->create());
        ApprovalRequest::query()->create([
            'id' => (string) Str::uuid(), 'request_type' => 'isolate_device', 'request_ref_id' => 'ref-1', 'risk_level' => 'high',
            'reason' => 'Suspicious process tree', 'status' => 'pending', 'expires_at' => now()->addHour(),
        ]);
        ApprovalRequest::query()->create(['id' => (string) Str::uuid(), 'request_type' => 'reboot_device', 'request_ref_id' => 'ref-2', 'risk_level' => 'low', 'status' => 'approved']);

        $tr = (string) $this->actingAs($user)->withSession(['locale' => 'tr'])->get(route('admin.intelligence.approvals'))->assertOk()->getContent();
        $this->assertStringContainsString('Kararınızı bekleyenler', $tr);

        $localizer = app(UiTextLocalizer::class);
        foreach (['approvals', 'health', 'risk', 'incidents', 'remediation', 'actions', 'autonomy', 'assistant'] as $page) {
            $en = (string) $this->actingAs($user)->withSession(['locale' => 'en'])->get(route('admin.intelligence.'.$page))->getContent();
            // The seeded request type, its typed reason and the relative time are data, shown as stored.
            $left = array_values(array_filter($localizer->untranslated($en, 'tr'), fn ($t) => ! in_array($t, ['Isolate device', 'Reboot device', 'Suspicious process tree'], true) && ! str_contains((string) $t, ' from now')));
            $this->assertSame([], $left, $page);
        }
        foreach (['decisions', 'policies', 'mappings', 'catalog', 'simulate'] as $page) {
            $en = (string) $this->actingAs($user)->withSession(['locale' => 'en'])->get(route('admin.intelligence.autonomous.'.$page))->getContent();
            $this->assertSame([], array_values($localizer->untranslated($en, 'tr')), $page);
        }
    }

    private function grantPermission(User $user, string $permissionSlug, string $roleName, string $roleSlug): void
    {
        $permission = Permission::query()->firstOrCreate(['slug' => $permissionSlug], ['name' => $permissionSlug]);
        $role = Role::query()->firstOrCreate(['slug' => $roleSlug], ['id' => (string) Str::uuid(), 'name' => $roleName]);
        $role->permissions()->syncWithoutDetaching([$permission->id]);
        $user->roles()->syncWithoutDetaching([$role->id]);
        $user->refresh();
    }
}
