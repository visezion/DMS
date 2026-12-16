<?php

namespace Tests\Unit\Agent;

use PHPUnit\Framework\TestCase;

/**
 * The agent and engine builds run on the DMS server. MSBuild and the C# compiler keep server processes running after a build unless
 * told not to; on a 4 GB test server they held about 750 MB and the next build pushed the server into swapping until it stopped
 * answering. Every build path must switch them off.
 */
class BuildScriptsLeaveNoServerTest extends TestCase
{
    private const SETTINGS = ['MSBUILDDISABLENODEREUSE', 'DOTNET_CLI_USE_MSBUILD_SERVER', 'UseSharedCompilation'];

    public function test_every_build_path_switches_off_the_msbuild_and_compiler_servers(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (['scripts/build-agent.sh', 'scripts/build-agent.ps1', 'app/Services/Protection/EngineBuildService.php'] as $file) {
            $text = (string) file_get_contents($root.'/'.$file);
            foreach (self::SETTINGS as $setting) {
                $this->assertStringContainsString($setting, $text, $file.' must set '.$setting);
            }
        }
    }
}
