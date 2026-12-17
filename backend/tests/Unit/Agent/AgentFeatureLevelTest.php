<?php

namespace Tests\Unit\Agent;

use App\Services\Agent\AgentVersionGuard;
use PHPUnit\Framework\TestCase;

/** The agent build form refuses numbers below SOURCE_FEATURE_LEVEL; it must stay at or above every feature's minimum agent. */
class AgentFeatureLevelTest extends TestCase
{
    public function test_the_feature_level_covers_every_minimum_agent_version(): void
    {
        $root = dirname(__DIR__, 3).'/app';
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $found = [];
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            preg_match_all("/const\s+\w*MIN\w*AGENT\w*\s*=\s*'(\d+\.\d+\.\d+)'/", (string) file_get_contents($file->getPathname()), $m);
            foreach ($m[1] as $version) {
                $found[] = $version;
                $this->assertTrue(version_compare(AgentVersionGuard::SOURCE_FEATURE_LEVEL, $version, '>='), $file->getFilename().' needs agent '.$version);
            }
        }
        $this->assertContains('1.10.0', $found);
    }

    public function test_the_suggested_build_version_is_never_below_the_feature_level(): void
    {
        $this->assertSame(AgentVersionGuard::SOURCE_FEATURE_LEVEL, AgentVersionGuard::suggestedBuildVersion([]));
        $this->assertSame(AgentVersionGuard::SOURCE_FEATURE_LEVEL, AgentVersionGuard::suggestedBuildVersion(['1.0.0', 'dev']));
        $this->assertSame(AgentVersionGuard::SOURCE_FEATURE_LEVEL, AgentVersionGuard::suggestedBuildVersion(['1.9.9', '1.10.3+abc']));
        $this->assertSame('1.15.13', AgentVersionGuard::suggestedBuildVersion(['1.9.9', '1.15.12+abc']));
    }
}
