<?php

namespace Tests\Unit\Protection;

use App\Services\Protection\ProtectionStatus;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Contract 1.5: display status derivation, first match wins.
 */
class DisplayStatusDerivationTest extends TestCase
{
    /**
     * @return array<string,array{0:bool,1:bool,2:?string,3:bool,4:bool,5:string}>
     */
    public static function derivationTable(): array
    {
        // offline, everReported, effective_state, restart_required, critical_error => expected
        return [
            '1 offline wins over everything' => [true, true, 'error', true, true, 'offline'],
            '1 offline even when never reported' => [true, false, null, false, false, 'offline'],
            '2 never reported => unknown' => [false, false, 'protected', false, false, 'unknown'],
            '3 unsupported' => [false, true, 'unsupported', false, false, 'unsupported'],
            '3 unsupported beats error flag' => [false, true, 'unsupported', true, true, 'unsupported'],
            '4 effective error' => [false, true, 'error', false, false, 'error'],
            '4 critical report error on a protected device' => [false, true, 'protected', false, true, 'error'],
            '4 critical report error beats maintenance' => [false, true, 'maintenance', false, true, 'error'],
            '5 maintenance' => [false, true, 'maintenance', false, false, 'maintenance'],
            '5 maintenance beats pending restart' => [false, true, 'maintenance', true, false, 'maintenance'],
            '6 pending restart on protected' => [false, true, 'protected', true, false, 'pending_restart'],
            '6 pending restart on unprotected' => [false, true, 'unprotected', true, false, 'pending_restart'],
            '6 pending restart on partial' => [false, true, 'partial', true, false, 'pending_restart'],
            '7 protected' => [false, true, 'protected', false, false, 'protected'],
            '8 unprotected' => [false, true, 'unprotected', false, false, 'unprotected'],
            '9 partial maps to error' => [false, true, 'partial', false, false, 'error'],
            '10 unknown state' => [false, true, 'unknown', false, false, 'unknown'],
            '10 missing state' => [false, true, null, false, false, 'unknown'],
            '10 unrecognised state' => [false, true, 'degraded', false, false, 'unknown'],
        ];
    }

    #[DataProvider('derivationTable')]
    public function test_derivation_follows_the_contract_table(
        bool $offline,
        bool $everReported,
        ?string $effectiveState,
        bool $restartRequired,
        bool $criticalError,
        string $expected,
    ): void {
        $this->assertSame(
            $expected,
            ProtectionStatus::deriveDisplayStatus($offline, $everReported, $effectiveState, $restartRequired, $criticalError)
        );
    }

    public function test_every_derivable_status_is_a_known_display_status(): void
    {
        foreach (self::derivationTable() as [$offline, $reported, $state, $restart, $critical]) {
            $this->assertContains(
                ProtectionStatus::deriveDisplayStatus($offline, $reported, $state, $restart, $critical),
                ProtectionStatus::DISPLAY_STATUSES
            );
        }
    }

    public function test_offline_is_strictly_older_than_the_threshold(): void
    {
        $now = CarbonImmutable::parse('2026-11-27 12:00:00', 'UTC');

        $this->assertFalse(ProtectionStatus::isOffline($now->subMinutes(14), 15, $now));
        $this->assertFalse(ProtectionStatus::isOffline($now->subMinutes(15), 15, $now), 'exactly at the threshold is still online');
        $this->assertTrue(ProtectionStatus::isOffline($now->subMinutes(15)->subSecond(), 15, $now));
        $this->assertTrue(ProtectionStatus::isOffline(null, 15, $now), 'a device that was never seen is offline');
    }

    public function test_offline_threshold_is_never_below_one_minute(): void
    {
        $now = CarbonImmutable::parse('2026-11-27 12:00:00', 'UTC');

        $this->assertTrue(ProtectionStatus::isOffline($now->subMinutes(2), 0, $now));
        $this->assertFalse(ProtectionStatus::isOffline($now->subSeconds(30), 0, $now));
    }
}
