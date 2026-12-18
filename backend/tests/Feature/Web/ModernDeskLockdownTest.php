<?php

namespace Tests\Feature\Web;

use App\Support\UiTextLocalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesLockdownFixtures;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Modern view, Application control: the gate, the rulebook, the release rail and the PC card, with every classic form kept. */
class ModernDeskLockdownTest extends TestCase
{
    use CreatesLockdownFixtures;
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_the_overview_is_a_gate_with_the_same_forms_and_routes(): void
    {
        $alice = $this->lockdownUser();
        [$policy, [$a, $b]] = $this->auditPolicyOnGroup($alice, 2);
        $this->storeReport($a, ['audit_hours' => 96]);
        $this->storeReport($b, ['audit_hours' => 12]);
        $this->actingAs($alice);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.lockdown.index'))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only gl-app gl-lock', $html);
        $this->assertStringContainsString('The gate', $html);
        $this->assertSame(1, substr_count($html, 'data-gl-device="'.$a->id.'"'));
        $this->assertStringContainsString('action="'.route('admin.lockdown.apps.allow').'"', $html);
        $this->assertStringContainsString('name="confirm_password"', $html);
        $this->assertStringContainsString('name="kind" value="hash"', $html);
        $this->assertStringContainsString('href="'.route('admin.lockdown.devices.show', ['deviceId' => $a->id]).'"', $html);
        $this->assertStringContainsString('href="'.route('admin.lockdown.policies.show', ['policyId' => $policy->id]).'"', $html);
        $this->assertStringContainsString('html[data-ui="modern"] [data-gl-classic] { display: none !important; }', $html);
        $this->assertStringContainsString('prefers-reduced-motion', $html);
        // The classic page stays underneath for the classic view.
        $this->assertStringContainsString('data-lockdown-devices', $html);
        $this->assertStringNotContainsString('PCS', $html);
    }

    public function test_the_policy_page_keeps_every_enforce_confirmation(): void
    {
        $alice = $this->lockdownUser();
        [$policy, $devices] = $this->auditPolicyOnGroup($alice, 2);
        foreach ($devices as $d) {
            $this->storeReport($d, ['audit_hours' => 96]);
        }
        $this->actingAs($alice);

        $html = (string) $this->withSession(['locale' => 'en'])->get(route('admin.lockdown.policies.show', ['policyId' => $policy->id]))->assertOk()->getContent();

        $this->assertStringContainsString('mu-only gl-app gl-pol', $html);
        $this->assertStringContainsString('data-gl-request-enforce', $html);
        $this->assertStringContainsString('action="'.route('admin.lockdown.policies.request-enforce', ['policyId' => $policy->id]).'"', $html);
        $this->assertStringContainsString('Type ENFORCE to confirm', $html);
        $this->assertSame(2, substr_count($html, 'data-gl-gate-row='));
        $this->assertStringContainsString('name="confirm_password"', $html);
    }

    public function test_the_policies_page_and_the_pc_page_render_with_their_forms(): void
    {
        $alice = $this->lockdownUser();
        [$policy, [$a]] = $this->auditPolicyOnGroup($alice, 1);
        $this->storeReport($a, ['audit_hours' => 10]);
        $this->actingAs($alice);

        $list = (string) $this->withSession(['locale' => 'en'])->get(route('admin.lockdown.policies'))->assertOk()->getContent();
        $this->assertStringContainsString('The rulebook', $list);
        $this->assertStringContainsString('action="'.route('admin.lockdown.policies.store').'"', $list);
        $this->assertStringContainsString('name="preset"', $list);
        $this->assertStringContainsString('name="target"', $list);

        $pc = (string) $this->withSession(['locale' => 'en'])->get(route('admin.lockdown.devices.show', ['deviceId' => $a->id]))->assertOk()->getContent();
        $this->assertStringContainsString('mu-only gl-app gl-pc', $pc);
        $this->assertStringContainsString('action="'.route('admin.lockdown.devices.kill-switch', ['deviceId' => $a->id]).'"', $pc);
        $this->assertStringContainsString('action="'.route('admin.lockdown.devices.remove', ['deviceId' => $a->id]).'"', $pc);
        $this->assertStringContainsString('Type REMOVE to confirm', $pc);
    }

    public function test_every_page_is_translated(): void
    {
        $alice = $this->lockdownUser();
        [$policy, [$a, $b]] = $this->auditPolicyOnGroup($alice, 2);
        $this->storeReport($a, ['audit_hours' => 96]);
        $this->storeReport($b, ['audit_hours' => 12]);
        $this->actingAs($alice);

        $urls = [
            route('admin.lockdown.index'),
            route('admin.lockdown.policies'),
            route('admin.lockdown.policies.show', ['policyId' => $policy->id]),
            route('admin.lockdown.devices.show', ['deviceId' => $a->id]),
        ];
        $missing = [];
        foreach ($urls as $url) {
            $en = (string) $this->withSession(['locale' => 'en'])->get($url)->assertOk()->getContent();
            $missing[$url] = array_values(array_filter(app(UiTextLocalizer::class)->untranslated($en, 'tr', ['labtool', 'exe', 'chemlab', 'program', 'files', 'students', 'users', 'lab', 'lockdown', 'default', 'domain', 'controllers', 'policy', 'fun', 'games', 'boom']), fn ($t) => ! preg_match('/Lab 1|LAB-PC/', $t)));
        }
        $this->assertSame([], array_filter($missing));
        $this->assertStringContainsString('Kapı', (string) $this->withSession(['locale' => 'tr'])->get($urls[0])->getContent());
    }
}
