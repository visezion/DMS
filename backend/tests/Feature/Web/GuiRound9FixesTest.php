<?php

namespace Tests\Feature\Web;

use App\Domain\Autonomy\AutonomousConfidenceService;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Models\Policy;
use App\Models\PolicyVersion;
use App\Services\Helpdesk\TicketService;
use App\Support\AutonomyLabels;
use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Browser re-test round 9: policy, package, job, group and intelligence pages and the header search. */
class GuiRound9FixesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private function policy(): Policy
    {
        $policy = Policy::query()->create(['id' => (string) Str::uuid(), 'name' => 'Pol r9', 'slug' => 'pol-r9', 'category' => 'general', 'status' => 'draft', 'priority' => 50]);
        PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => 1, 'status' => 'active']);

        return $policy;
    }

    public function test_the_policy_detail_page_wraps_its_rows_on_a_phone(): void
    {
        $policy = $this->policy();
        $html = $this->actingAs($this->makeSuperAdmin())->get(route('admin.policies.show', $policy->id))->assertOk()->getContent();
        $this->assertStringContainsString('policy-assign-form', $html);
        $this->assertStringContainsString('.policy-assign-form { grid-template-columns: minmax(0, 1fr); }', $html);
        $this->assertMatchesRegularExpression('/min-w-0 flex-wrap items-center gap-2"[^>]*>\s*<button type="button"[^>]*use-preset-btn/', $html);
    }

    public function test_the_policy_detail_page_is_turkish_with_the_agreed_words(): void
    {
        $policy = $this->policy();
        $html = html_entity_decode($this->actingAs($this->makeSuperAdmin())->withSession(['locale' => 'tr'])->get(route('admin.policies.show', $policy->id))->assertOk()->getContent(), ENT_QUOTES);
        foreach (['Sürümü yayınla', 'Sürüm değişikliklerini kaydet', 'Sürüm durumu', 'özel JSON / komut'] as $word) {
            $this->assertStringContainsString($word, $html);
        }
        foreach (['Yayınla Sürüm', 'Sürümü Kaydet Değişiklikler', 'Sürüm Durum', 'özel JSON / command'] as $bad) {
            $this->assertStringNotContainsString($bad, $html);
        }
    }

    public function test_the_policy_create_form_shows_errors_under_the_fields(): void
    {
        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin)->from(route('admin.policies'))->post(route('admin.policies.create'), ['name' => '', 'slug' => '', 'category' => ''])->assertRedirect(route('admin.policies'));
        $html = $this->actingAs($admin)->withSession(['errors' => session('errors')])->get(route('admin.policies'))->getContent();
        $this->assertStringContainsString('border-red-500', $html);
        foreach (['name', 'slug', 'category'] as $field) {
            $this->assertMatchesRegularExpression('/name="'.$field.'"[^>]*border-red-500|border-red-500[^>]*name="'.$field.'"/', $html);
        }
        $this->assertGreaterThanOrEqual(3, substr_count($html, 'role="alert"'));
    }

    public function test_the_policy_search_has_an_empty_message_and_a_counter(): void
    {
        $this->policy();
        $html = $this->actingAs($this->makeSuperAdmin())->get(route('admin.policies'))->assertOk()->getContent();
        $this->assertStringContainsString('id="policy-search-empty"', $html);
        $this->assertStringContainsString('No policies match this search.', $html);
        $this->assertStringContainsString('1 of 1 shown', $html);
        $this->assertStringContainsString('1 total', $html);
        $tr = $this->actingAs($this->makeSuperAdmin())->withSession(['locale' => 'tr'])->get(route('admin.policies'))->getContent();
        $this->assertStringContainsString('Bu aramayla eşleşen ilke yok.', $tr);
        $this->assertStringContainsString('1 / 1 gösteriliyor', $tr);
    }

    public function test_the_job_form_has_an_apply_policy_example_and_a_placeholder_that_follows_the_type(): void
    {
        $html = $this->actingAs($this->makeSuperAdmin())->get(route('admin.jobs'))->assertOk()->getContent();
        $this->assertStringContainsString('apply_policy: {"rules":[{"type":"registry"', $html);
        $this->assertStringContainsString('payload.placeholder = JSON.stringify(templates[job])', $html);
        $this->assertStringContainsString('setTemplate(selected, payloadEdited);', $html);
    }

    public function test_the_package_deploy_form_shows_its_errors_under_the_fields(): void
    {
        $admin = $this->makeSuperAdmin();
        $package = PackageModel::query()->create(['id' => (string) Str::uuid(), 'name' => 'R9 App', 'slug' => 'vendor.r9', 'publisher' => 'V', 'package_type' => 'winget', 'is_active' => true]);
        $version = PackageVersion::query()->create([
            'id' => (string) Str::uuid(), 'package_id' => $package->id, 'version' => '1.0.0', 'channel' => 'stable',
            'install_args' => ['winget_id' => 'Vendor.R9'], 'detection_rules' => ['type' => 'version', 'value' => '1.0.0'], 'is_deprecated' => false,
        ]);
        $html = $this->actingAs($admin)->from(route('admin.packages.show', $package->id))->followingRedirects()
            ->post(route('admin.packages.versions.deploy', $version->id), ['deploy_version' => $version->id, 'target_scope' => 'device', 'public_base_url' => 'not a url'])
            ->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="public_base_url"[^>]*border-red-500/', $html);
        $this->assertStringContainsString('The server address PCs download from field must be a valid URL.', html_entity_decode($html));

        $html = $this->actingAs($admin)->from(route('admin.packages.show', $package->id))->followingRedirects()
            ->post(route('admin.packages.versions.deploy', $version->id), ['deploy_version' => $version->id, 'target_scope' => 'device', 'public_base_url' => 'http://10.0.0.5'])
            ->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/class="deploy-target-id[^"]*border-red-500/', $html);
        $this->assertMatchesRegularExpression('/<p class="mt-1 text-xs text-red-700" role="alert">Select a target device\/group, or use &quot;all&quot;\.<\/p>/', $html);
    }

    public function test_turkish_validation_names_equal_the_visible_labels(): void
    {
        $localizer = app(UiTextLocalizer::class);
        $labels = trans('validation.labels', [], 'tr');
        $this->assertSame(mb_strtolower($localizer->translatePlain('PC to add', 'tr')['text']), mb_strtolower($labels['pc_to_add']));
        $this->assertSame(mb_strtolower($localizer->translatePlain('Server address PCs download from', 'tr')['text']), mb_strtolower($labels['server_address']));
        $this->assertSame('kısa ad (slug)', trans('validation.attributes.slug', [], 'tr'));
        $this->assertSame('Kısa ad (slug)', $localizer->translatePlain('Slug', 'tr')['text']);
    }

    public function test_leftover_english_on_the_device_and_package_pages_is_turkish(): void
    {
        $t = fn (string $text) => app(UiTextLocalizer::class)->translatePlain($text, 'tr')['text'];
        $this->assertSame('Paketi aç', $t('Open package'));
        $this->assertSame('Kaldır', $t('Uninstall'));
        $this->assertSame('İlke ataması, cihaz bu işi almadan önce kaldırıldı.', $t('The policy assignment was removed before the device received this job.'));
        $this->assertSame('Ajan ilkesi kaydedildi ve 3 cihaza imzalı ajan ilkesi olarak gönderildi.', $t('Agent policy saved and sent as a signed agent policy to 3 device(s).'));
        $this->assertStringStartsWith('örn. {"product_code"', $t('e.g. {"product_code":"{GUID}"} or {"command":"C:\\\\Apps\\\\MyApp\\\\uninstall.exe /S"}'));
    }

    public function test_the_group_create_form_hides_members_for_dynamic_groups_even_over_the_flex_field(): void
    {
        $html = $this->actingAs($this->makeSuperAdmin())->get(route('admin.groups.create-page'))->assertOk()->getContent();
        $this->assertStringContainsString('.group-create-form [hidden] { display: none !important; }', $html);
        $this->assertStringContainsString('memberFields.hidden = dynamic', $html);
    }

    public function test_the_group_page_tabs_are_a_real_tablist(): void
    {
        $group = DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'R9 group']);
        $html = $this->actingAs($this->makeSuperAdmin())->get(route('admin.groups.show', $group->id))->assertOk()->getContent();
        $this->assertStringContainsString('role="tablist"', $html);
        $this->assertStringContainsString('role="tab" id="tab-software" aria-controls="software" aria-selected="false"', $html);
        $this->assertStringContainsString('aria-controls="pcs" aria-selected="true"', $html);
        $this->assertStringContainsString('<section id="software" role="tabpanel" aria-labelledby="tab-software"', $html);
        $this->assertStringContainsString("item.tab.setAttribute('aria-selected'", $html);
    }

    public function test_the_blocked_preview_header_says_blocked_and_the_rationale_uses_the_shown_form(): void
    {
        $admin = $this->makeSuperAdmin();
        $device = Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'R9-PC', 'os_name' => 'Windows 11', 'status' => 'online', 'agent_version' => '1.0']);
        $catalog = array_keys(app(\App\Domain\Remediation\ActionCatalog::class)->all());
        \App\Models\AutonomousResponsePolicy::query()->create([
            'id' => (string) Str::uuid(), 'tenant_id' => null, 'name' => 'Block all', 'scope_type' => 'global', 'scope_id' => null, 'trigger_type' => 'any',
            'minimum_risk_score' => 0, 'allowed_actions' => [], 'blocked_actions' => $catalog, 'autonomy_mode' => 'recommend_only', 'minimum_confidence' => 10,
            'requires_rollback_plan' => false, 'max_actions_per_hour' => 10, 'cooldown_minutes' => 0, 'enabled' => true,
        ]);
        $html = $this->actingAs($admin)->post(route('admin.intelligence.autonomous.simulate.run'), ['trigger_source' => 'manual_simulation', 'trigger_type' => 'malware_detected', 'severity' => 'high', 'risk_score' => 85, 'device_id' => $device->id])->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-preview-status>Blocked by policy<\/span>/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-preview-status>Generated</', $html);

        $summary = (string) data_get(app(AutonomousConfidenceService::class)->score(['trigger_type' => 'malware_detected', 'severity' => 'high', 'risk_score' => 85], ['action_key' => 'notify_admin', 'mapping_id' => null], [])['summary'] ?? '', '');
        $this->assertDoesNotMatchRegularExpression('/\d\.\d\d because/', $summary);
        $this->assertDoesNotMatchRegularExpression('/\.$/', $summary);
        $this->assertNotNull(AutonomyLabels::parseRationale('Confidence 60% because malware_detected is elevated, telemetry corroboration is 60, and notify_admin is low with current policy alignment 35'));
    }

    public function test_the_header_search_finds_tickets_by_a_part_of_the_number(): void
    {
        $admin = $this->makeSuperAdmin();
        $ticket = app(TicketService::class)->create(['subject' => 'Printer jams', 'type' => 'incident', 'priority' => 'medium'], $admin);
        $other = app(TicketService::class)->create(['subject' => 'No picture', 'type' => 'incident', 'priority' => 'medium'], $admin);
        $find = fn (string $q): array => collect($this->actingAs($admin)->getJson(route('admin.search', ['q' => $q]))->assertOk()->json('results'))->where('type', 'ticket')->pluck('label')->all();

        $this->assertCount(2, $find('TKT'));
        $this->assertCount(2, $find('TKT-0000'));
        $this->assertCount(1, $find('TKT-'.str_pad((string) $ticket->number, 5, '0', STR_PAD_LEFT)));
        $this->assertCount(1, $find('tkt-'.str_pad((string) $other->number, 5, '0', STR_PAD_LEFT)));
        $this->assertCount(1, $find('0000'.$ticket->number));
        $this->assertSame([], $find('TKT-9999'));
    }

    public function test_the_autonomous_policy_list_labels_its_numeric_fields_and_mappings_can_shrink(): void
    {
        $admin = $this->makeSuperAdmin();
        \App\Models\AutonomousResponsePolicy::query()->create([
            'id' => (string) Str::uuid(), 'tenant_id' => null, 'name' => 'Labelled', 'scope_type' => 'global', 'scope_id' => null, 'trigger_type' => 'any',
            'minimum_risk_score' => 40, 'allowed_actions' => [], 'blocked_actions' => [], 'autonomy_mode' => 'recommend_only', 'minimum_confidence' => 78,
            'requires_rollback_plan' => false, 'max_actions_per_hour' => 4, 'cooldown_minutes' => 30, 'enabled' => true,
        ]);
        $html = $this->actingAs($admin)->get(route('admin.intelligence.autonomous.policies'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<span[^>]*>Minimum Risk Score<\/span><input type="number" name="minimum_risk_score" value="40"/', $html);
        $this->assertMatchesRegularExpression('/<span[^>]*>Cooldown Minutes<\/span><input type="number" name="cooldown_minutes" value="30"/', $html);
        $tr = $this->actingAs($admin)->withSession(['locale' => 'tr'])->get(route('admin.intelligence.autonomous.policies'))->getContent();
        $this->assertStringContainsString('Asgari Güven', $tr);

        $mappings = $this->actingAs($admin)->get(route('admin.intelligence.autonomous.mappings'))->assertOk()->getContent();
        $this->assertStringContainsString('minmax(0, 0.9fr) minmax(0, 1.1fr)', $mappings);
        $this->assertStringNotContainsString('xl:grid-cols-[0.9fr,1.1fr]', $mappings);
    }
}
