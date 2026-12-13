<?php

namespace Tests\Feature\Policies;

use App\Services\Policies\PolicyCatalogService;
use App\Services\Policies\PolicyRemovalRuleBuilder;
use App\Services\Policies\PolicyRuleTypes;
use App\Services\Policies\PolicyRuleValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Enable Remote Desktop" only set fDenyTSConnections=0: a lab PC on a Public network listened on 3389 and Windows Firewall dropped
 * every connection. The preset is now a remote_desktop rule (registry and a scoped firewall rule, checked by the agent).
 */
class RemoteDesktopRuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_enable_preset_is_a_remote_desktop_rule_limited_to_the_local_subnet(): void
    {
        $preset = collect(app(PolicyCatalogService::class)->policyCatalog())->firstWhere('key', 'enable_rdp');

        $this->assertSame('remote_desktop', $preset['rule_type']);
        $this->assertSame(['enabled' => true, 'allow_from' => ['localsubnet']], $preset['rule_json']);
        $this->assertNull(app(PolicyRuleValidator::class)->validateRuleConfig('remote_desktop', $preset['rule_json']));
        $this->assertContains('remote_desktop', PolicyRuleTypes::FORM_TYPES);
        $this->assertStringContainsString('only from the PC\'s own subnet', $preset['description']);
    }

    public function test_valid_configs_are_accepted(): void
    {
        $validator = app(PolicyRuleValidator::class);
        foreach ([
            [],
            ['enabled' => false],
            ['allow_from' => ['LocalSubnet']],
            ['allow_from' => ['10.20.0.0/16', '192.168.1.5', '10.0.0.1-10.0.0.50', 'fd00::/8']],
        ] as $config) {
            $this->assertNull($validator->validateRuleConfig('remote_desktop', $config), json_encode($config));
        }
    }

    public function test_open_to_everyone_and_malformed_configs_are_refused(): void
    {
        $validator = app(PolicyRuleValidator::class);
        foreach ([
            ['allow_from' => ['any']],
            ['allow_from' => ['0.0.0.0/0']],
            ['allow_from' => ['::/0']],
            ['allow_from' => ['10.0.0.0/8 remoteip=any']],
            ['allow_from' => ['10.0.0.1" dir=out']],
            ['allow_from' => []],
            ['allow_from' => '10.0.0.0/8'],
            ['allow_from' => ['10.0.0.1-fd00::1']],
            ['enabled' => 'yes'],
            ['port' => 3390],
        ] as $config) {
            $this->assertNotNull($validator->validateRuleConfig('remote_desktop', $config), json_encode($config));
        }
    }

    public function test_removing_an_enable_turns_remote_desktop_off_and_removing_a_disable_does_nothing(): void
    {
        $builder = app(PolicyRemovalRuleBuilder::class);

        $this->assertSame(
            [['type' => 'remote_desktop', 'config' => ['enabled' => false], 'enforce' => true]],
            $builder->buildRemovalRulesForPolicyRule('remote_desktop', ['enabled' => true, 'allow_from' => ['localsubnet']])
        );
        $this->assertSame([], $builder->buildRemovalRulesForPolicyRule('remote_desktop', ['enabled' => false]));
    }

    public function test_the_policy_page_offers_the_rule_type_with_a_turkish_label(): void
    {
        $this->assertSame('Remote Desktop', \App\Support\Admin\RuleTypeLabel::label('remote_desktop'));
        $this->assertSame('Uzak Masaüstü', app(\App\Support\UiTextLocalizer::class)->translatePlain('Remote Desktop', 'tr')['text'] ?? null);
    }
}
