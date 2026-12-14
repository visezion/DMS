<?php

namespace Tests\Feature\Diagnostics;

use App\Services\Diagnostics\DiagnosticsReportCleaner;
use App\Services\Diagnostics\DiagnosticsRules;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The rules of "Diagnose this PC", one table row per situation: pure functions, no database. */
class DiagnosticsRulesTest extends TestCase
{
    private const GB = 1073741824;

    /** @return array<string,mixed> a healthy PC as the server sees it */
    private function facts(array $over = []): array
    {
        return $over + ['now' => now(), 'last_seen_at' => now()->subMinute(), 'agent_version' => '1.14.0', 'active_agent_version' => '1.14.0', 'pc_note' => null,
            'failed_jobs' => ['total' => 0, 'reasons' => []], 'disks' => [], 'pending_reboot' => [], 'protection' => null, 'app_control' => null, 'printing_used' => false, 'printing' => null];
    }

    /** @return array<string,mixed> a healthy report */
    private function report(array $over = []): array
    {
        return array_replace_recursive([
            'schema' => 'dms.diagnostics.v1', 'collected_at' => now()->toIso8601String(),
            'agent' => ['version' => '1.14.0', 'outbox_pending' => 0, 'signature_bypass' => false],
            'os' => ['caption' => 'Windows 11 Pro', 'pending_reboot' => false, 'pending_reboot_reasons' => []],
            'disks' => [['drive' => 'C:', 'total_bytes' => 100 * self::GB, 'free_bytes' => 50 * self::GB]],
            'services' => [], 'network' => ['server_host' => 'dms.example.org', 'dns_ok' => true, 'tcp_ok' => true],
            'events' => [], 'agent_log' => [], 'errors' => [],
        ], $over);
    }

    private function codes(array $findings): array
    {
        return array_column($findings, 'code');
    }

    private function find(array $findings, string $code): ?array
    {
        foreach ($findings as $f) {
            if ($f['code'] === $code) {
                return $f;
            }
        }

        return null;
    }

    public function test_a_healthy_pc_says_so_clearly(): void
    {
        $findings = DiagnosticsRules::findings($this->facts(), $this->report());

        $this->assertSame(['all_ok'], $this->codes($findings));
        $this->assertSame('ok', $findings[0]['severity']);
        $this->assertSame('ok', DiagnosticsRules::worst($findings));
    }

    public function test_server_only_diagnosis_of_a_healthy_pc_still_says_ok_and_notes_the_missing_part(): void
    {
        $findings = DiagnosticsRules::findings($this->facts(['pc_note' => 'This PC is offline, so it could not run its own check.']), null);

        $this->assertSame(['pc_part_missing', 'all_ok'], $this->codes($findings));
    }

    /** @return iterable<string,array{0:array<string,mixed>,1:?array<string,mixed>,2:string,3:string}> */
    public static function situations(): iterable
    {
        $gb = self::GB;
        $report = fn (array $over): array => array_replace_recursive([
            'schema' => 'dms.diagnostics.v1', 'agent' => ['outbox_pending' => 0, 'signature_bypass' => false], 'os' => ['pending_reboot' => false, 'pending_reboot_reasons' => []],
            'disks' => [['drive' => 'C:', 'total_bytes' => 100 * $gb, 'free_bytes' => 50 * $gb]], 'services' => [], 'network' => ['dns_ok' => true, 'tcp_ok' => true], 'events' => [], 'agent_log' => [], 'errors' => [],
        ], $over);

        yield 'never seen' => [['last_seen_at' => null], null, 'offline', 'warning'];
        yield 'offline for 20 minutes' => [['last_seen_at' => Carbon::now()->subMinutes(20)], null, 'offline', 'warning'];
        yield 'offline for 3 days' => [['last_seen_at' => Carbon::now()->subDays(3)], null, 'offline', 'critical'];
        yield 'old agent' => [['agent_version' => '1.12.0', 'active_agent_version' => '1.14.1'], null, 'agent_old', 'warning'];
        yield 'failed jobs' => [['failed_jobs' => ['total' => 4, 'reasons' => [['reason' => 'E_TIMEOUT', 'count' => 3], ['reason' => 'disk full', 'count' => 1]]]], null, 'failed_jobs', 'warning'];
        yield 'low disk from the server inventory' => [['disks' => [['drive' => 'C:', 'total_bytes' => 100 * $gb, 'free_bytes' => 4 * $gb]]], null, 'low_disk', 'warning'];
        yield 'very low disk' => [[], $report(['disks' => [['drive' => 'C:', 'total_bytes' => 500 * $gb, 'free_bytes' => 1 * $gb]]]), 'low_disk', 'critical'];
        yield 'low disk by percent' => [[], $report(['disks' => [['drive' => 'C:', 'total_bytes' => 1000 * $gb, 'free_bytes' => 80 * $gb]]]), 'low_disk', 'warning'];
        yield 'pending reboot on the server side' => [['pending_reboot' => ['patch']], null, 'pending_reboot', 'warning'];
        yield 'pending reboot reported by the PC' => [[], $report(['os' => ['pending_reboot' => true, 'pending_reboot_reasons' => ['windows_update']]]), 'pending_reboot', 'warning'];
        yield 'protection error' => [['protection' => ['has_critical_error' => true, 'errors' => [['message' => 'overlay full']]]], null, 'protection_error', 'critical'];
        yield 'app control blocks DMS' => [['app_control' => ['mode' => 'enforce', 'dms_blocked' => 2, 'dms_would_block' => 0]], null, 'app_control_blocks_dms', 'critical'];
        yield 'app control would block DMS' => [['app_control' => ['mode' => 'audit', 'dms_blocked' => 0, 'dms_would_block' => 2]], null, 'app_control_would_block_dms', 'warning'];
        yield 'printing failed' => [['printing' => ['failed' => 1, 'refusal' => '']], null, 'printing_sync_failed', 'warning'];
        yield 'signature bypass' => [[], $report(['agent' => ['signature_bypass' => true]]), 'signature_bypass', 'critical'];
        yield 'outbox backlog' => [[], $report(['agent' => ['outbox_pending' => 40]]), 'outbox_backlog', 'warning'];
        yield 'huge outbox backlog' => [[], $report(['agent' => ['outbox_pending' => 500]]), 'outbox_backlog', 'critical'];
        yield 'dns failed' => [[], $report(['network' => ['dns_ok' => false, 'tcp_ok' => null]]), 'dns_failed', 'critical'];
        yield 'tcp failed' => [[], $report(['network' => ['dns_ok' => true, 'tcp_ok' => false]]), 'tcp_failed', 'critical'];
        yield 'spooler stopped while printing is used' => [['printing_used' => true], $report(['services' => [['name' => 'Spooler', 'status' => 'stopped', 'start_type' => 'automatic']]]), 'service_spooler', 'critical'];
        yield 'windows update disabled' => [[], $report(['services' => [['name' => 'wuauserv', 'status' => 'stopped', 'start_type' => 'disabled']]]), 'service_wuauserv', 'warning'];
        yield 'a dms service stopped' => [[], $report(['services' => [['name' => 'DmsProtectionEngine', 'status' => 'stopped', 'start_type' => 'automatic']]]), 'service_dms', 'warning'];
        yield 'time service stopped' => [[], $report(['services' => [['name' => 'W32Time', 'status' => 'stopped', 'start_type' => 'automatic']]]), 'service_stopped', 'warning'];
        yield 'agent log errors' => [[], $report(['agent_log' => [['level' => 'error', 'message' => 'check-in failed']]]), 'agent_log_errors', 'info'];
        yield 'disk errors in the event log' => [[], $report(['events' => [['log' => 'System', 'source' => 'disk', 'event_id' => 7, 'level' => 'error', 'count' => 3, 'message' => 'The device has a bad block']]]), 'event_disk', 'critical'];
        yield 'ntfs errors in the event log' => [[], $report(['events' => [['log' => 'System', 'source' => 'Ntfs', 'event_id' => 55, 'level' => 'error', 'count' => 1, 'message' => 'corrupt']]]), 'event_disk', 'critical'];
        yield 'service crash' => [[], $report(['events' => [['log' => 'System', 'source' => 'Service Control Manager', 'event_id' => 7034, 'level' => 'error', 'count' => 5, 'message' => 'The Print Spooler service terminated unexpectedly. It has done this 2 time(s).']]]), 'event_service_crash', 'warning'];
        yield 'program crash' => [[], $report(['events' => [['log' => 'Application', 'source' => 'Application Error', 'event_id' => 1000, 'level' => 'error', 'count' => 2, 'message' => 'Faulting application name: stats.exe, version: 21.0.0.0']]]), 'event_app_crash', 'warning'];
        yield 'unexpected shutdown' => [[], $report(['events' => [['log' => 'System', 'source' => 'Microsoft-Windows-Kernel-Power', 'event_id' => 41, 'level' => 'critical', 'count' => 1, 'message' => 'rebooted without cleanly shutting down']]]), 'event_unexpected_shutdown', 'warning'];
        yield 'frequent unknown error' => [[], $report(['events' => [['log' => 'Application', 'source' => 'SomeVendor', 'event_id' => 9, 'level' => 'error', 'count' => 30, 'message' => 'Something odd']]]), 'event_frequent', 'info'];
        yield 'a part of the check failed' => [[], $report(['errors' => [['section' => 'events', 'message' => 'access denied']]]), 'section_error', 'info'];
    }

    /**
     * @param  array<string,mixed>  $factsOverride
     * @param  array<string,mixed>|null  $report
     */
    #[DataProvider('situations')]
    public function test_each_situation_gives_its_finding_with_the_right_severity(array $factsOverride, ?array $report, string $code, string $severity): void
    {
        $findings = DiagnosticsRules::findings($this->facts($factsOverride), $report === null ? null : array_replace_recursive($this->report(), $report));

        $found = $this->find($findings, $code);
        $this->assertNotNull($found, $code.' expected, got '.implode(',', $this->codes($findings)));
        $this->assertSame($severity, $found['severity']);
        foreach (['title', 'detail', 'fix'] as $part) {
            $this->assertNotSame('', trim($found[$part]), $code.' has no '.$part);
        }
        foreach ($found['facts'] as $fact) {
            $this->assertArrayHasKey('label', $fact);
            $this->assertArrayHasKey('value', $fact);
        }
        if ($severity !== 'info') {
            $this->assertNotContains('all_ok', $this->codes($findings), 'a problem must not be followed by "no problems"');
        }
    }

    public function test_findings_are_ordered_by_severity(): void
    {
        $findings = DiagnosticsRules::findings(
            $this->facts(['failed_jobs' => ['total' => 1, 'reasons' => []], 'last_seen_at' => now()->subDays(2)]),
            $this->report(['network' => ['dns_ok' => false], 'errors' => [['section' => 'x', 'message' => 'y']]])
        );
        $rank = ['critical' => 0, 'warning' => 1, 'info' => 2, 'ok' => 3];
        $levels = array_map(fn ($f) => $rank[$f['severity']], $findings);
        $sorted = $levels;
        sort($sorted);

        $this->assertSame($sorted, $levels);
        $this->assertSame('critical', $findings[0]['severity']);
        $this->assertSame('critical', DiagnosticsRules::worst($findings));
    }

    public function test_a_sidebyside_error_names_the_program_and_the_matching_visual_cpp_package(): void
    {
        $message = 'Activation context generation failed for "C:\\Program Files\\Stats\\stats.exe". Dependent Assembly Microsoft.VC90.CRT,processorArchitecture="amd64",version="9.0.21022.8" could not be found.';
        $findings = DiagnosticsRules::findings($this->facts(), $this->report(['events' => [['log' => 'Application', 'source' => 'SideBySide', 'event_id' => 33, 'level' => 'error', 'count' => 4, 'message' => $message]]]));

        $f = $this->find($findings, 'event_sidebyside');
        $this->assertNotNull($f);
        $values = implode(' | ', array_column($f['facts'], 'value'));
        $this->assertStringContainsString('stats.exe', $values);
        $this->assertStringNotContainsString('Program Files', $values, 'only the file name is shown');
        $this->assertStringContainsString('2008', $values);
        $this->assertStringContainsString('Visual C++', $f['fix'].' '.$values);
        $this->assertSame('admin.packages', $f['route']);
    }

    public function test_visual_cpp_years_are_read_from_the_message(): void
    {
        $this->assertSame(['2005'], DiagnosticsRules::vcRuntimeYears('Microsoft.VC80.CRT'));
        $this->assertSame(['2010'], DiagnosticsRules::vcRuntimeYears('Microsoft.VC100.MFC'));
        $this->assertSame(['2015-2022'], DiagnosticsRules::vcRuntimeYears('VC140 and Microsoft.VC142.CRT'));
        $this->assertSame([], DiagnosticsRules::vcRuntimeYears('no runtime named'));
        $this->assertNull(DiagnosticsRules::programFrom('nothing quoted'));
        $this->assertSame('app.exe', DiagnosticsRules::programFrom('failed for "C:\\x\\y\\app.exe". more'));
    }

    public function test_the_system_drive_is_c_or_the_first_sized_drive(): void
    {
        $this->assertSame('C:', DiagnosticsRules::systemDisk([['drive' => 'D:', 'total_bytes' => 5], ['drive' => 'C:', 'total_bytes' => 5]])['drive']);
        $this->assertSame('D:', DiagnosticsRules::systemDisk([['drive' => 'E:', 'total_bytes' => 0], ['drive' => 'D:', 'total_bytes' => 5]])['drive']);
        $this->assertNull(DiagnosticsRules::systemDisk([]));
    }

    public function test_a_stopped_spooler_is_ignored_when_printing_is_not_used(): void
    {
        $findings = DiagnosticsRules::findings($this->facts(['printing_used' => false]), $this->report(['services' => [['name' => 'Spooler', 'status' => 'stopped', 'start_type' => 'manual']]]));

        $this->assertSame(['all_ok'], $this->codes($findings));
    }

    public function test_a_manual_start_service_that_is_stopped_is_normal(): void
    {
        $findings = DiagnosticsRules::findings($this->facts(), $this->report(['services' => [['name' => 'BITS', 'status' => 'stopped', 'start_type' => 'manual'], ['name' => 'wuauserv', 'status' => 'stopped', 'start_type' => 'manual']]]));

        $this->assertSame(['all_ok'], $this->codes($findings));
    }

    public function test_secrets_in_text_are_removed(): void
    {
        $text = DiagnosticsReportCleaner::text('login failed password=Hunter2! token: abc123def Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.payload.sig and '.str_repeat('A1b2', 12), 400);

        $this->assertStringNotContainsString('Hunter2', $text);
        $this->assertStringNotContainsString('abc123def', $text);
        $this->assertStringNotContainsString('eyJhbGci', $text);
        $this->assertStringNotContainsString(str_repeat('A1b2', 12), $text);
        $this->assertStringContainsString('login failed', $text);
    }
}
