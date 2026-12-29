<?php

namespace Tests\Feature\Protection\Web;

use App\Models\Device;
use App\Models\DmsJob;
use App\Models\ProtectionCommand;
use App\Models\User;
use App\Services\Policies\PolicyCatalogService;
use App\Support\Protection\UwfBaseline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;

/**
 * The Microsoft UWF group of the protection action list: set up, freeze and unfreeze, sent only to PCs UWF can serve; the others are
 * listed as skipped on the review page and never get a command.
 */
class UwfActionsTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesProtectionWebFixtures;
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manager = $this->makeUser(['protection.view', 'protection.operate', 'protection.manage']);
        $this->actingAs($this->manager);
    }

    private function uwfNotSetUp(string $hostname = 'EDU-NEW-01'): Device
    {
        return $this->deviceWithState($hostname, [
            'active_provider' => null, 'requested_mode' => null, 'effective_state' => 'unprotected', 'display_status' => 'unprotected',
            'providers' => [['id' => 'uwf', 'available' => false, 'reason' => 'feature_not_installed', 'details' => ['edition_id' => 'Education']]],
        ]);
    }

    private function uwfProtected(string $hostname = 'EDU-UWF-01'): Device
    {
        return $this->deviceWithState($hostname, [
            'active_provider' => 'uwf', 'requested_mode' => 'frozen',
            'providers' => [['id' => 'uwf', 'available' => true, 'reason' => 'ok', 'details' => []]],
        ]);
    }

    private function proPc(): Device
    {
        return $this->deviceWithState('PRO-PC-01', [
            'active_provider' => null, 'requested_mode' => null, 'effective_state' => 'unprotected', 'display_status' => 'unprotected',
            'providers' => [['id' => 'uwf', 'available' => false, 'reason' => 'edition_unsupported', 'details' => ['edition_id' => 'Professional']]],
        ]);
    }

    private function vhdxPc(): Device
    {
        return $this->deviceWithState('VHDX-PC-01', [
            'active_provider' => 'vhdx', 'requested_mode' => 'frozen',
            'providers' => [
                ['id' => 'uwf', 'available' => true, 'reason' => 'ok', 'details' => []],
                ['id' => 'vhdx', 'available' => true, 'reason' => 'ok', 'details' => ['implemented' => true]],
            ],
        ]);
    }

    /** @param list<string> $deviceIds */
    private function start(string $op, array $deviceIds): TestResponse
    {
        return $this->from(route('admin.protection.devices'))->post(route('admin.protection.actions.start'), ['op' => $op, 'device_ids' => $deviceIds]);
    }

    private function tokenOf(TestResponse $response): string
    {
        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertMatchesRegularExpression('#/admin/protection/actions/review/[A-Za-z0-9]{40}$#', $location);

        return substr($location, -40);
    }

    /** @param array<string,mixed> $input */
    private function confirm(string $token, array $input): TestResponse
    {
        return $this->from(route('admin.protection.actions.review', $token))->post(route('admin.protection.actions.confirm', $token), $input);
    }

    public function test_the_action_list_has_a_microsoft_uwf_group_with_set_up_freeze_and_unfreeze(): void
    {
        $this->uwfProtected();

        $html = $this->get(route('admin.protection.devices'))->assertOk()->getContent();
        $this->assertStringContainsString('<optgroup label="Microsoft UWF"', $html);
        foreach (['uwf_setup' => 'UWF: set up and freeze C:', 'uwf_freeze_now' => 'UWF: freeze now (restart now)', 'uwf_freeze_next' => 'UWF: freeze on next restart',
            'uwf_thaw_now' => 'UWF: unfreeze now (restart now)', 'uwf_thaw_next' => 'UWF: unfreeze on next restart'] as $key => $label) {
            $this->assertMatchesRegularExpression('/<option value="'.$key.'"\s*>'.preg_quote($label, '/').'/', $html, $key);
        }
    }

    public function test_set_up_sends_the_uwf_baseline_only_to_pcs_uwf_can_serve(): void
    {
        $edu = $this->uwfNotSetUp();
        $pro = $this->proPc();
        $vhdx = $this->vhdxPc();

        $token = $this->tokenOf($this->start('uwf_setup', [$edu->id, $pro->id, $vhdx->id]));
        $this->get(route('admin.protection.actions.review', $token))->assertOk()
            ->assertSee('PRO-PC-01')
            ->assertSee('has no Microsoft UWF (UWF needs Enterprise, Education or IoT Enterprise', false)
            ->assertSee('This PC is protected by DMS Native Protection, not Microsoft UWF.')
            ->assertSee('If the UWF feature is not turned on yet');

        $this->confirm($token, ['restart_when' => 'if_no_users', 'restart_delay' => 60, 'restart_message' => 'UWF setup'])->assertRedirect();

        $commands = ProtectionCommand::query()->get();
        $this->assertCount(1, $commands);
        $this->assertSame($edu->id, $commands[0]->device_id);
        $this->assertSame('configure', $commands[0]->action);
        $params = $commands[0]->params;
        $this->assertSame('uwf', $params['provider']);
        $this->assertSame([['volume' => 'C:', 'protect' => true]], $params['volumes']);
        $this->assertSame('frozen', $params['initial_mode']);
        $this->assertSame(['dms_agent_state', 'domain_trust'], $params['exclusion_presets']);
        $this->assertTrue($params['disable_fast_startup']);
        $this->assertSame('if_no_users', $params['restart']['when']);
        $this->assertSame(1, DmsJob::query()->where('job_type', 'protection_configure')->count());
    }

    public function test_freeze_and_unfreeze_go_only_to_pcs_that_uwf_protects(): void
    {
        $uwf = $this->uwfProtected();
        $notSetUp = $this->uwfNotSetUp();
        $vhdx = $this->vhdxPc();
        $pro = $this->proPc();

        $token = $this->tokenOf($this->start('uwf_thaw_now', [$uwf->id, $notSetUp->id, $vhdx->id, $pro->id]));
        $this->get(route('admin.protection.actions.review', $token))->assertOk()
            ->assertSee('Microsoft UWF is not set up on this PC yet. Run "UWF: set up and freeze C:" first.')
            ->assertSee('This PC is protected by DMS Native Protection, not Microsoft UWF. Use the general freeze and thaw actions for it.')
            ->assertSee('has no Microsoft UWF', false);
        $this->confirm($token, ['restart_when' => 'now', 'restart_delay' => 30, 'restart_message' => '', 'reason' => 'Install updates'])->assertRedirect();

        $commands = ProtectionCommand::query()->where('action', 'set_mode')->get();
        $this->assertCount(1, $commands);
        $this->assertSame($uwf->id, $commands[0]->device_id);
        $this->assertSame('thawed', $commands[0]->params['mode']);
        $this->assertSame('now', $commands[0]->params['restart']['when']);

        // Freeze on next restart needs no review for one PC and is skipped on a PC without UWF.
        $this->start('uwf_freeze_next', [$vhdx->id])->assertRedirect();
        $this->assertSame(1, ProtectionCommand::query()->count());
        $this->start('uwf_freeze_next', [$uwf->id])->assertRedirect();
        $frozen = ProtectionCommand::query()->latest('created_at')->where('device_id', $uwf->id)->get()->firstWhere('params.mode', 'frozen');
        $this->assertNotNull($frozen);
        $this->assertSame('none', $frozen->params['restart']['when']);
    }

    public function test_the_uwf_policy_preset_and_the_set_up_action_send_the_same_configuration(): void
    {
        $preset = collect(app(PolicyCatalogService::class)->policyCatalog())->firstWhere('key', 'workstation_protection_baseline');
        $this->assertSame(UwfBaseline::CONFIG, $preset['rule_json']);
        $this->assertSame([
            'provider' => 'uwf',
            'volumes' => [['volume' => 'C:', 'protect' => true]],
            'overlay' => ['type' => 'disk', 'max_size_mb' => 4096, 'warning_threshold_mb' => 3072, 'critical_threshold_mb' => 3584],
            'exclusion_presets' => ['dms_agent_state', 'domain_trust'],
            'disable_fast_startup' => true,
            'initial_mode' => 'frozen',
        ], UwfBaseline::CONFIG);
    }

    public function test_the_uwf_actions_and_their_skip_reasons_are_turkish(): void
    {
        $uwf = $this->uwfProtected();
        $notSetUp = $this->uwfNotSetUp();
        $vhdx = $this->vhdxPc();
        $pro = $this->proPc();

        $list = (string) $this->withSession(['locale' => 'tr'])->get(route('admin.protection.devices'))->assertOk()->getContent();
        $this->assertStringContainsString('<optgroup label="Koruma modu"', $list);
        $this->assertStringContainsString('<optgroup label="Konsol parolası"', $list);
        $this->assertStringContainsString('UWF: kur ve C: sürücüsünü dondur', $list);

        $localizer = app(\App\Support\UiTextLocalizer::class);
        $allowed = ['DMS', 'PC', 'UWF', 'EDU-UWF-01', 'EDU-NEW-01', 'VHDX-PC-01', 'PRO-PC-01', 'MB', 'devices'];
        foreach (['uwf_thaw_now' => [$uwf, $notSetUp, $vhdx, $pro], 'uwf_setup' => [$notSetUp, $vhdx, $pro, $uwf]] as $op => $devices) {
            // untranslated() reads the English page and lists every phrase that has no Turkish entry.
            $location = (string) $this->withSession(['locale' => 'en'])->from(route('admin.protection.devices'))
                ->post(route('admin.protection.actions.start'), ['op' => $op, 'device_ids' => array_map(fn (Device $d) => $d->id, $devices)])
                ->headers->get('Location');
            $html = (string) $this->get($location)->assertOk()->assertSee('PRO-PC-01')->getContent();
            $left = array_values(array_filter($localizer->untranslated($html, 'tr', $allowed), fn (string $p) => preg_match('/ on \d+ devices?$/', $p) !== 1));
            $this->assertSame([], $left, $op);
        }
    }

    public function test_uwf_actions_are_only_offered_for_pcs_whose_windows_edition_has_uwf(): void
    {
        $edu = $this->uwfNotSetUp();
        $uwf = $this->uwfProtected();
        $pro = $this->proPc();
        $unknown = $this->deviceWithState('NO-REPORT-01', ['active_provider' => null, 'providers' => null]);

        // PC page: a Pro PC has no Microsoft UWF group among its actions; Education PCs (set up or not) have it.
        $this->get(route('admin.protection.devices.show', $pro->id))->assertOk()->assertDontSee('data-op-group="uwf"', false)->assertSee('data-op-group="mode"', false);
        $this->get(route('admin.protection.devices.show', $unknown->id))->assertOk()->assertDontSee('data-op-group="uwf"', false);
        foreach ([$edu, $uwf] as $device) {
            $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->assertSee('data-op-group="uwf"', false);
        }

        // Computers list: each PC's checkbox says whether its edition has UWF; the page script shows the UWF group only for those.
        $html = (string) $this->get(route('admin.protection.devices'))->assertOk()->getContent();
        foreach ([[$edu, '1'], [$uwf, '1'], [$pro, '0'], [$unknown, '0']] as [$device, $flag]) {
            $this->assertMatchesRegularExpression('/name="device_ids\[\]" value="'.$device->id.'" data-uwf="'.$flag.'"/', $html, $device->hostname);
        }
        $this->assertStringContainsString('optgroup[data-op-group="uwf"]', $html);
    }

    public function test_the_edition_rule(): void
    {
        $this->assertTrue(UwfBaseline::editionSupports('uwf', null));
        $this->assertTrue(UwfBaseline::editionSupports(null, [['id' => 'uwf', 'available' => false, 'reason' => 'feature_not_installed']]));
        $this->assertTrue(UwfBaseline::editionSupports('vhdx', [['id' => 'uwf', 'available' => true, 'reason' => 'ok']]));
        $this->assertFalse(UwfBaseline::editionSupports(null, [['id' => 'uwf', 'available' => false, 'reason' => 'edition_unsupported']]));
        $this->assertFalse(UwfBaseline::editionSupports('vhdx', [['id' => 'vhdx', 'available' => true, 'reason' => 'ok']]));
        $this->assertFalse(UwfBaseline::editionSupports(null, null));
    }

    public function test_the_pc_page_offers_set_up_uwf_now_on_a_pc_uwf_can_protect(): void
    {
        $edu = $this->uwfNotSetUp();
        $this->get(route('admin.protection.devices.show', $edu->id))->assertOk()
            ->assertSee('data-quick-action="uwf_setup"', false)
            ->assertSee('Set up UWF now');

        $pro = $this->proPc();
        $this->get(route('admin.protection.devices.show', $pro->id))->assertOk()->assertDontSee('data-quick-action="uwf_setup"', false);
    }
}
