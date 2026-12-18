<?php

namespace Tests\Feature\Web;

use App\Models\GroupPolicy\GpoChange;
use App\Services\GroupPolicy\GpoJobs;
use App\Services\GroupPolicy\GpoResultIngestor;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\GroupPolicyFixtures;
use Tests\TestCase;

/** Modern view, Group Policy: the shelf, the journal, the layer stack and the object header, with the classic forms kept. */
class ModernDeskGroupPolicyTest extends TestCase
{
    use CreatesProtectionFixtures;
    use GroupPolicyFixtures;
    use RefreshDatabase;

    private string $instanceId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGroupPolicy();
        $this->instanceId = $this->sambaConnection()->id;
        $this->actingAs($this->makeSuperAdmin());
    }

    public function test_the_list_is_a_shelf_of_tiles_with_the_create_and_import_forms(): void
    {
        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.gpo.index'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only gl-app gl-shelf', $html);
        $this->assertStringContainsString('mu-only gl-app gl-gp-head', $html);
        $this->assertStringContainsString('data-gl-gpo="'.self::LAB_GPO.'"', $html);
        $this->assertStringContainsString('href="'.route('admin.gpo.show', trim(self::LAB_GPO, '{}')).'"', $html);
        $this->assertStringContainsString('action="'.route('admin.gpo.store').'"', $html);
        $this->assertStringContainsString('action="'.route('admin.gpo.import').'"', $html);
        $this->assertStringContainsString('name="with_filters"', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-gl-classic] { display: none !important; }', $html);
        // The classic table is still there for the classic view.
        $this->assertStringContainsString('data-gpo-table', $html);
    }

    public function test_the_object_header_keeps_the_section_links_and_the_domain_write_forms_stay_classic(): void
    {
        $lab = trim(self::LAB_GPO, '{}');
        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.gpo.show', $lab).'?tab=links')->assertOk()->getContent();

        $this->assertStringContainsString('mu-only gl-app gl-obj', $html);
        $this->assertStringContainsString('href="'.route('admin.gpo.show', $lab).'?tab=status"', $html);
        $this->assertStringContainsString('data-gpo-link-form', $html);
        $this->assertStringContainsString('name="confirm_sensitive"', $html);
        $status = (string) $this->get(route('admin.gpo.show', $lab).'?tab=status')->assertOk()->getContent();
        $this->assertStringContainsString('name="confirm_name"', $status);
    }

    public function test_the_history_is_a_journal_and_the_pc_page_a_layer_stack(): void
    {
        GpoChange::query()->create(['connector_instance_id' => $this->instanceId, 'target_type' => 'gpo', 'gpo_guid' => self::LAB_GPO, 'gpo_name' => 'Students - Lab lockdown', 'action' => 'rename', 'status' => 'succeeded', 'actor_user_id' => null, 'before' => ['name' => 'A'], 'after' => ['name' => 'B']]);
        $journal = (string) $this->withSession(['locale' => 'en'])->get(route('admin.gpo.history'))->assertOk()->getContent();
        $this->assertStringContainsString('mu-only gl-app gl-journal', $journal);
        $this->assertStringContainsString('data-gl-st="succeeded"', $journal);
        $this->assertStringContainsString('A → B', $journal);

        $device = $this->makeDevice(['hostname' => 'LAB-PC01', 'agent_version' => '1.7.9']);
        $device->forceFill(['tags' => ['inventory' => ['device_identity' => ['domain_joined' => true]]]])->save();
        $device = $device->fresh();
        $job = app(GpoJobs::class)->queueReport($device, null);
        app(GpoResultIngestor::class)->ingestJobResult($device, $job, [
            'schema' => 1, 'collected_at' => '2026-12-04T15:00:00Z', 'domain_joined' => true,
            'computer' => ['account' => 'DMSLAB\\LAB-PC01$', 'som' => 'OU=Lab,'.self::BASE, 'site' => 'Default-First-Site-Name', 'last_refresh_at' => '2026-12-04T14:58:00Z', 'slow_link' => false,
                'applied' => [['guid' => strtolower(self::LAB_GPO), 'name' => 'Students - Lab lockdown', 'link_som' => 'dmslab.example/Lab', 'link_order' => 1, 'enforced' => true]],
                'denied' => [['guid' => self::DCP, 'name' => 'Default Domain Controllers Policy', 'reason' => 'security', 'link_som' => 'dmslab.example/Domain Controllers']],
                'extensions' => [], 'errors' => []],
            'user' => null, 'user_skipped_reason' => 'no_domain_user',
        ]);
        $stack = (string) $this->withSession(['locale' => 'en'])->get(route('admin.gpo.device', $device->id))->assertOk()->getContent();
        $this->assertStringContainsString('mu-only gl-app gl-stack', $stack);
        $this->assertStringContainsString('gl-layer--ghost', $stack);
        $this->assertStringContainsString('action="'.route('admin.gpo.devices.refresh', $device->id).'"', $stack);
        $this->assertStringContainsString('action="'.route('admin.gpo.devices.report', $device->id).'"', $stack);
    }

    public function test_every_page_is_translated(): void
    {
        $device = $this->makeDevice(['hostname' => 'LAB-PC02', 'agent_version' => '1.7.9']);
        GpoChange::query()->create(['connector_instance_id' => $this->instanceId, 'target_type' => 'gpo', 'gpo_guid' => self::LAB_GPO, 'gpo_name' => 'Students - Lab lockdown', 'action' => 'settings', 'status' => 'failed', 'actor_user_id' => null, 'error' => 'boom', 'after' => ['loaded' => 2, 'removed' => 1]]);
        $lab = trim(self::LAB_GPO, '{}');
        $missing = [];
        foreach ([route('admin.gpo.index'), route('admin.gpo.history'), route('admin.gpo.device', $device->id), route('admin.gpo.show', $lab), route('admin.gpo.show', $lab).'?tab=links'] as $url) {
            $en = (string) $this->withSession(['locale' => 'en'])->get($url)->assertOk()->getContent();
            $missing[$url] = array_values(array_filter(app(UiTextLocalizer::class)->untranslated($en, 'tr', ['labtool', 'exe', 'chemlab', 'program', 'files', 'students', 'users', 'lab', 'lockdown', 'default', 'domain', 'controllers', 'policy', 'fun', 'games', 'boom']), fn ($t) => ! preg_match('/Lab 1|LAB-PC/', $t)));
        }
        $this->assertSame([], array_filter($missing));
        $this->assertStringContainsString('Çakışmalar', (string) $this->withSession(['locale' => 'tr'])->get(route('admin.gpo.index'))->getContent());
    }
}
