<?php

declare(strict_types=1);

namespace App\Services\Diagnostics;

use App\Services\Agent\AgentVersionGuard;
use Carbon\CarbonInterface;

/**
 * The rules of "Diagnose this PC": from what the server knows about a PC (facts) and, when the PC answered, its cleaned report, they
 * work out findings in plain words: what is wrong, why it matters, the next step. Pure functions, no database access (DiagnosticsFacts
 * gathers the facts), so every rule is tested with a table.
 *
 * A finding is {severity: critical|warning|info|ok, code, title, detail, fix, facts: list<string>, route: ?string}. Titles, details and
 * fixes are fixed sentences (so they can be translated); everything that varies (names, numbers, programs) goes into `facts`.
 * Findings are ordered by severity; when nothing is wrong one "ok" finding says so.
 *
 * Facts: now, last_seen_at, agent_version, active_agent_version, pc_note, failed_jobs {total, reasons[{reason,count}]},
 * disks [{drive,total_bytes,free_bytes}], pending_reboot list<string> (patch|app_control|protection), protection {has_critical_error,
 * errors}, app_control {mode,dms_blocked,dms_would_block}, printing_used, printing {failed,refusal}.
 */
final class DiagnosticsRules
{
    public const SEVERITIES = ['critical', 'warning', 'info', 'ok'];
    public const OFFLINE_WARN_MINUTES = 15;
    public const OFFLINE_CRITICAL_MINUTES = 1440;
    public const OUTBOX_WARN = 10;
    public const OUTBOX_CRITICAL = 100;
    public const LOW_DISK_PERCENT = 10.0;
    public const LOW_DISK_BYTES = 5368709120; // 5 GiB
    public const CRITICAL_DISK_PERCENT = 3.0;
    public const CRITICAL_DISK_BYTES = 2147483648; // 2 GiB

    /**
     * @param  array<string,mixed>  $facts
     * @param  array<string,mixed>|null  $report  cleaned by DiagnosticsReportCleaner
     * @return list<array{severity:string,code:string,title:string,detail:string,fix:string,facts:list<string>,route:?string}>
     */
    public static function findings(array $facts, ?array $report): array
    {
        $out = [];
        $add = function (string $severity, string $code, string $title, string $detail, string $fix, array $items = [], ?string $route = null) use (&$out): void {
            $out[] = ['severity' => $severity, 'code' => $code, 'title' => $title, 'detail' => $detail, 'fix' => $fix,
                'facts' => array_values($items), 'route' => $route];
        };

        self::serverRules($facts, $report, $add);
        if ($report !== null) {
            self::reportRules($facts, $report, $add);
        }

        $rank = array_flip(self::SEVERITIES);
        $indexed = array_map(null, array_keys($out), $out);
        usort($indexed, fn (array $a, array $b): int => [$rank[$a[1]['severity']], $a[0]] <=> [$rank[$b[1]['severity']], $b[0]]);
        $out = array_map(fn (array $pair): array => $pair[1], $indexed);

        $problems = array_filter($out, fn (array $f): bool => in_array($f['severity'], ['critical', 'warning'], true));
        if ($problems === []) {
            $out[] = ['severity' => 'ok', 'code' => 'all_ok', 'title' => 'No problems found',
                'detail' => $report === null
                    ? 'DMS found nothing wrong in what the server knows about this PC. The PC itself did not report, so its own checks are missing.'
                    : 'DMS found nothing wrong on the server and on the PC.',
                'fix' => 'Nothing to do. If a program still does not work, look at the details below or ask the user what happens.', 'facts' => [], 'route' => null];
        }

        return $out;
    }

    /** The worst severity among findings: critical, warning, info or ok. */
    public static function worst(array $findings): string
    {
        foreach (['critical', 'warning', 'info'] as $level) {
            foreach ($findings as $f) {
                if (($f['severity'] ?? null) === $level) {
                    return $level;
                }
            }
        }

        return 'ok';
    }

    /**
     * @param  array<string,mixed>  $facts
     * @param  array<string,mixed>|null  $report
     * @param  callable(string,string,string,string,string,array<int,string>,?string):void  $add
     */
    private static function serverRules(array $facts, ?array $report, callable $add): void
    {
        $now = $facts['now'] ?? now();
        $seen = $facts['last_seen_at'] ?? null;
        $minutes = $seen instanceof CarbonInterface ? (int) abs($seen->diffInMinutes($now)) : null;
        if ($seen === null) {
            $add('warning', 'offline', 'This PC has never contacted DMS', 'No check-in of this PC was recorded.', 'Check that the agent is installed and running on the PC and that the PC can reach the server.', [], null);
        } elseif ($minutes >= self::OFFLINE_CRITICAL_MINUTES) {
            $add('critical', 'offline', 'This PC has been offline for more than a day', 'DMS has not heard from the PC for a long time, so nothing can be sent to it and its own data is old.', 'Check that the PC is switched on, on the network and that the DMS agent service runs. Then check again.', [self::f('Last seen', $seen->toDateTimeString())], null);
        } elseif ($minutes >= self::OFFLINE_WARN_MINUTES) {
            $add('warning', 'offline', 'This PC is offline', 'DMS has not heard from the PC for a while.', 'Check that the PC is switched on and on the network. It may simply be turned off.', [self::f('Last seen', $seen->toDateTimeString())], null);
        }

        $agent = AgentVersionGuard::normalize($facts['agent_version'] ?? null);
        $active = AgentVersionGuard::normalize($facts['active_agent_version'] ?? null);
        if ($agent !== null && $active !== null && version_compare($agent, $active, '<')) {
            $add('warning', 'agent_old', 'The DMS agent on this PC is older than the current release', 'An old agent may lack features and fixes.', 'Update the agent from Agent delivery.', [self::f('Installed', $agent), self::f('Current release', $active)], 'admin.agent');
        }

        $failed = (array) ($facts['failed_jobs'] ?? []);
        if ((int) ($failed['total'] ?? 0) > 0) {
            $items = [self::f('Failed in the last 7 days', (int) $failed['total'])];
            foreach (array_slice((array) ($failed['reasons'] ?? []), 0, 3) as $r) {
                $items[] = self::f('Reason', (int) ($r['count'] ?? 0).' x '.DiagnosticsReportCleaner::text($r['reason'] ?? '', 160));
            }
            $add('warning', 'failed_jobs', 'Jobs for this PC failed in the last 7 days', 'Software, policies or other tasks could not be completed on this PC.', 'Open the failed jobs below, read the reason and fix it (the most frequent reasons are listed). Then run the job again.', $items, null);
        }

        $disk = self::systemDisk((array) ($facts['disks'] ?? []));
        if ($disk !== null && $report === null) {
            self::diskFinding($disk, $add);
        }

        if (($facts['protection']['has_critical_error'] ?? false) === true) {
            $errors = array_map(fn ($e) => self::f('Error', DiagnosticsReportCleaner::text(is_array($e) ? ($e['message'] ?? $e['code'] ?? '') : $e, 160)), array_slice((array) ($facts['protection']['errors'] ?? []), 0, 3));
            $add('critical', 'protection_error', 'Workstation Protection reports an error on this PC', 'The protection engine could not do what it was asked, so the PC may not be protected or reset as planned.', 'Open Workstation Protection for this PC and follow its message.', $errors, 'admin.protection.devices');
        }

        $ac = $facts['app_control'] ?? null;
        if (is_array($ac) && (int) ($ac['dms_blocked'] ?? 0) > 0) {
            $add('critical', 'app_control_blocks_dms', 'Application control blocks DMS programs on this PC', 'The application control policy stops parts of DMS from running, so the PC may not do what DMS asks.', 'Open Application control, find the blocked DMS files and allow them, then apply the policy again.', [self::f('Blocked programs', (int) $ac['dms_blocked'])], 'admin.lockdown.index');
        } elseif (is_array($ac) && (int) ($ac['dms_would_block'] ?? 0) > 0) {
            $add('warning', 'app_control_would_block_dms', 'Application control would block DMS programs when it is enforced', 'The policy is only auditing now, but it lists DMS programs it would block.', 'Allow the DMS files in Application control before you switch to enforcing.', [self::f('Programs that would be blocked', (int) $ac['dms_would_block'])], 'admin.lockdown.index');
        }

        $printing = $facts['printing'] ?? null;
        if (is_array($printing) && ((int) ($printing['failed'] ?? 0) > 0 || ($printing['refusal'] ?? '') !== '')) {
            $items = [];
            if ((int) ($printing['failed'] ?? 0) > 0) {
                $items[] = self::f('Printers that failed', (int) $printing['failed']);
            }
            if (($printing['refusal'] ?? '') !== '') {
                $items[] = self::f('Message', DiagnosticsReportCleaner::text($printing['refusal'], 200));
            }
            $add('warning', 'printing_sync_failed', 'Printers could not be set up on this PC', 'DMS tried to give this PC its printers and something failed.', 'Open the Printers panel of this PC, read the message of the failed printer and fix it.', $items, 'admin.printing.index');
        }

        $sources = array_values(array_unique(array_map('strval', (array) ($facts['pending_reboot'] ?? []))));
        if ($sources !== [] && ($report === null || ($report['os']['pending_reboot'] ?? null) !== true)) {
            $names = ['patch' => 'Windows updates', 'app_control' => 'Application control', 'protection' => 'Workstation Protection'];
            $add('warning', 'pending_reboot', 'This PC needs a restart', 'A restart is waiting to finish an installation or a setting. Until then things may not work as expected.', 'Restart the PC when nobody is working on it.', array_map(fn ($s) => self::f('Waiting for', $names[$s] ?? $s), $sources), null);
        }

        if (! empty($facts['pc_note'])) {
            $add('info', 'pc_part_missing', 'The PC did not send its own check', DiagnosticsReportCleaner::text($facts['pc_note'], 400), 'The findings below come from what the server knows. Run the diagnosis again when the PC is online and has an up-to-date agent.', [], null);
        }
    }

    /**
     * @param  array<string,mixed>  $facts
     * @param  array<string,mixed>  $report
     * @param  callable(string,string,string,string,string,array<int,string>,?string):void  $add
     */
    private static function reportRules(array $facts, array $report, callable $add): void
    {
        $agent = (array) ($report['agent'] ?? []);
        $os = (array) ($report['os'] ?? []);
        $net = (array) ($report['network'] ?? []);

        if (($agent['signature_bypass'] ?? false) === true) {
            $add('critical', 'signature_bypass', 'Signature checking of commands is switched off on this PC', 'The agent accepts commands without checking that they come from this server. That is only meant for testing.', 'Turn the signature bypass off in the agent settings of the PC and restart the DMS agent service.', [], null);
        }

        $outbox = (int) ($agent['outbox_pending'] ?? 0);
        if ($outbox >= self::OUTBOX_WARN) {
            $add($outbox >= self::OUTBOX_CRITICAL ? 'critical' : 'warning', 'outbox_backlog', 'The PC has results it could not deliver to the server', 'The agent keeps results of finished jobs until the server accepts them. A long queue means the connection to the server is bad or the server refuses them.', 'Check the network connection of the PC and the server. The queue empties itself when the connection works.', [self::f('Results waiting', $outbox)], null);
        }

        $disks = (array) ($report['disks'] ?? []);
        $system = self::systemDisk($disks) ?? self::systemDisk((array) ($facts['disks'] ?? []));
        if ($system !== null) {
            self::diskFinding($system, $add);
        }

        $reasons = array_values(array_filter(array_map('strval', (array) ($os['pending_reboot_reasons'] ?? []))));
        if (($os['pending_reboot'] ?? false) === true) {
            $names = ['windows_update' => 'Windows Update', 'component_servicing' => 'Windows component servicing', 'file_rename' => 'Files waiting to be replaced', 'computer_rename' => 'Computer rename', 'domain_join' => 'Domain join'];
            $items = array_map(fn ($r) => self::f('Waiting for', $names[$r] ?? $r), $reasons);
            foreach ((array) ($facts['pending_reboot'] ?? []) as $s) {
                $items[] = self::f('Waiting for', ['patch' => 'Windows updates (DMS)', 'app_control' => 'Application control', 'protection' => 'Workstation Protection'][$s] ?? (string) $s);
            }
            $add('warning', 'pending_reboot', 'This PC needs a restart', 'A restart is waiting to finish an installation or a setting. Until then things may not work as expected.', 'Restart the PC when nobody is working on it.', array_values(array_unique($items, SORT_REGULAR)), null);
        }

        if (($net['dns_ok'] ?? null) === false) {
            $add('critical', 'dns_failed', 'The PC cannot find the DMS server by its name', 'The name of the server does not resolve on this PC, so the PC cannot reach DMS reliably.', 'Check the DNS settings and the network connection of the PC, and that the server name is registered in DNS.', [self::f('Server', (string) ($net['server_host'] ?? ''))], null);
        } elseif (($net['tcp_ok'] ?? null) === false) {
            $add('critical', 'tcp_failed', 'The PC cannot connect to the DMS server', 'The name of the server resolves, but the connection is refused or times out (firewall, wrong port, server down).', 'Check that the server runs and that no firewall blocks the connection between this PC and the server.', [self::f('Server', (string) ($net['server_host'] ?? ''))], null);
        }

        self::serviceRules((array) ($report['services'] ?? []), (bool) ($facts['printing_used'] ?? false), $add);
        self::eventRules((array) ($report['events'] ?? []), $add);

        $errors = array_values(array_filter((array) ($report['agent_log'] ?? []), fn ($l) => in_array($l['level'] ?? '', ['error', 'critical'], true)));
        if ($errors !== []) {
            $items = array_map(fn ($l) => self::f('Log line', (string) ($l['message'] ?? '')), array_slice($errors, 0, 3));
            array_unshift($items, self::f('Error lines in the agent log', count($errors)));
            $add('info', 'agent_log_errors', 'The Windows Application log has error lines from DMS or .NET programs', 'These lines may come from the DMS agent or from other .NET programs on the PC, so treat them as hints. The last error lines are listed.', 'Read the messages. If they repeat, restart the DMS agent service; if that does not help, look at the details below or reinstall the agent.', $items, null);
        }

        foreach (array_slice((array) ($report['errors'] ?? []), 0, 5) as $e) {
            $add('info', 'section_error', 'The PC could not collect one part of the check', 'One part of the PC check failed, so the findings may be incomplete.', 'Run the diagnosis again. If the same part fails again, look at the agent log of the PC.', [self::f('Part', (string) ($e['section'] ?? '')), self::f('Message', (string) ($e['message'] ?? ''))], null);
        }
    }

    /**
     * @param  list<array<string,mixed>>  $services
     * @param  callable(string,string,string,string,string,array<int,string>,?string):void  $add
     */
    private static function serviceRules(array $services, bool $printingUsed, callable $add): void
    {
        foreach ($services as $s) {
            $name = (string) ($s['name'] ?? '');
            $lower = strtolower($name);
            $label = trim((string) ($s['display_name'] ?? '')) !== '' ? $name.' ('.$s['display_name'].')' : $name;
            $running = ($s['status'] ?? '') === 'running';
            $start = (string) ($s['start_type'] ?? '');
            $auto = in_array($start, ['automatic', 'automatic_delayed'], true);

            if ($lower === 'spooler' && $printingUsed && ! $running) {
                $add('critical', 'service_spooler', 'The Print Spooler is not running', 'DMS gives this PC printers, but without the Print Spooler service nothing can print.', 'Start the Print Spooler service on the PC (and set it to automatic). Then ask DMS to sync the printers again.', [self::f('Service', $label)], null);
            } elseif ($lower === 'wuauserv' && $start === 'disabled') {
                $add('warning', 'service_wuauserv', 'Windows Update is switched off on this PC', 'The Windows Update service is disabled, so Windows and DMS patch management cannot install updates.', 'Set the Windows Update service back to manual or automatic.', [self::f('Service', $label)], null);
            } elseif (str_starts_with($lower, 'dms') && $auto && ! $running) {
                $add('warning', 'service_dms', 'A DMS service is not running on this PC', 'A DMS service that should start by itself is stopped.', 'Start the service on the PC. If it stops again, look at the agent log and the event log below.', [self::f('Service', $label)], null);
            } elseif ($auto && ! $running && in_array($lower, ['w32time', 'dnscache', 'lanmanworkstation', 'winmgmt'], true)) {
                $add('warning', 'service_stopped', 'An important Windows service is stopped', 'A Windows service that should run all the time is stopped. Network, time or management features may not work.', 'Start the service on the PC and find out why it stopped (see the event log below).', [self::f('Service', $label)], null);
            }
        }
    }

    /**
     * @param  list<array<string,mixed>>  $events
     * @param  callable(string,string,string,string,string,array<int,string>,?string):void  $add
     */
    private static function eventRules(array $events, callable $add): void
    {
        $known = [];
        foreach ($events as $e) {
            $source = strtolower((string) ($e['source'] ?? ''));
            $id = (int) ($e['event_id'] ?? 0);
            $count = (int) ($e['count'] ?? 0);
            $message = (string) ($e['message'] ?? '');
            $head = self::eventFacts($e);

            if ($source === 'sidebyside') {
                $years = self::vcRuntimeYears($message);
                $program = self::programFrom($message);
                $items = $head;
                if ($program !== null) {
                    $items[] = self::f('Program', $program);
                }
                $items[] = $years !== [] ? self::f('Missing package', 'Microsoft Visual C++ '.implode(' / ', $years).' Redistributable') : self::f('Missing package', 'Microsoft Visual C++ 2015-2022 Redistributable (first guess, the message names no year)');
                $add('warning', 'event_sidebyside', 'A program cannot start because a Visual C++ runtime is missing', 'Windows reports a side-by-side (SideBySide) error: a program needs a Microsoft Visual C++ runtime that is not installed on this PC.', 'Install the matching Microsoft Visual C++ Redistributable package (x64 and x86) from the software packages, then start the program again.', $items, 'admin.packages');
                $known[] = $e;
            } elseif (in_array($source, ['disk', 'ntfs', 'volmgr', 'stornvme', 'storahci', 'iastora', 'storport'], true)) {
                $add('critical', 'event_disk', 'Windows reports disk errors on this PC', 'Errors from the disk or the file system (Disk or Ntfs) can mean a failing disk or cable. Data may be lost.', 'Back up important files, then check the disk (chkdsk and the disk vendor tool). Replace the disk if the errors continue.', $head, null);
                $known[] = $e;
            } elseif ($source === 'service control manager' && in_array($id, [7031, 7034], true)) {
                $name = null;
                if (preg_match('/The (.{1,80}?) service (?:terminated unexpectedly|terminated)/i', $message, $m) === 1) {
                    $name = $m[1];
                }
                $items = $head;
                if ($name !== null) {
                    $items[] = self::f('Service', $name);
                }
                $add('warning', 'event_service_crash', 'A Windows service keeps crashing', 'The Service Control Manager reports that a service stopped unexpectedly (event 7031 or 7034).', 'Find the service in the list, check its recovery settings and its own log, and update or reinstall the software it belongs to.', $items, null);
                $known[] = $e;
            } elseif ($source === 'application error' && $id === 1000) {
                $program = null;
                if (preg_match('/Faulting application name:\s*([^,\s]{1,120})/i', $message, $m) === 1) {
                    $program = $m[1];
                }
                $items = $head;
                if ($program !== null) {
                    $items[] = self::f('Program', $program);
                }
                $add('warning', 'event_app_crash', 'A program crashed on this PC', 'Windows logged an Application Error (event 1000): a program stopped because of an error.', 'Update or reinstall the program named below. If it crashes right after a change, undo that change.', $items, null);
                $known[] = $e;
            } elseif ($source === 'application hang' && $id === 1002) {
                $add('info', 'event_app_hang', 'A program stopped responding on this PC', 'Windows logged that a program hung (event 1002).', 'If it happens often, update or reinstall the program.', $head, null);
                $known[] = $e;
            } elseif ($source === 'microsoft-windows-kernel-power' && $id === 41) {
                $add('warning', 'event_unexpected_shutdown', 'The PC restarted without a clean shutdown', 'Windows logged Kernel-Power event 41: the PC lost power, crashed or was switched off with the power button.', 'Check the power supply and cables. If the PC crashes by itself, check the memory and the drivers.', $head, null);
                $known[] = $e;
            }
        }

        $others = array_values(array_filter($events, fn ($e) => ! in_array($e, $known, true) && (int) ($e['count'] ?? 0) >= 10));
        usort($others, fn ($a, $b) => (int) ($b['count'] ?? 0) <=> (int) ($a['count'] ?? 0));
        foreach (array_slice($others, 0, 3) as $e) {
            $items = self::eventFacts($e);
            if (($e['message'] ?? '') !== '') {
                $items[] = self::f('Message', (string) $e['message']);
            }
            $add('info', 'event_frequent', 'An error is logged again and again on this PC', 'A Windows error without a known cause in DMS repeats often. It may be harmless, or it may point to the real problem.', 'Search for the source and event number with the message below, or ask the vendor of that software.', $items, null);
        }
    }

    /**
     * @param  list<array<string,mixed>>  $disks
     * @param  callable(string,string,string,string,string,array<int,string>,?string):void  $add
     */
    private static function diskFinding(array $disk, callable $add): void
    {
        $total = (int) ($disk['total_bytes'] ?? 0);
        $free = (int) ($disk['free_bytes'] ?? 0);
        if ($total <= 0) {
            return;
        }
        $percent = $free * 100 / $total;
        if ($percent >= self::LOW_DISK_PERCENT && $free >= self::LOW_DISK_BYTES) {
            return;
        }
        $critical = $percent < self::CRITICAL_DISK_PERCENT || $free < self::CRITICAL_DISK_BYTES;
        $add($critical ? 'critical' : 'warning', 'low_disk', 'The system drive is almost full', 'Windows and DMS need free space for updates, installers and logs. A full drive makes installations and updates fail.', 'Free space: empty the Recycle Bin and the Temp folder, remove programs nobody uses, or add disk space.', [
            self::f('Drive', (string) ($disk['drive'] ?? 'C:')),
            self::f('Free space', self::gb($free).' of '.self::gb($total).' ('.round($percent).' percent)'),
        ], null);
    }

    /**
     * The system drive: C: when listed, else the first drive that has a size.
     *
     * @param  list<array<string,mixed>>  $disks
     * @return array<string,mixed>|null
     */
    public static function systemDisk(array $disks): ?array
    {
        $usable = array_values(array_filter($disks, fn ($d) => is_array($d) && (int) ($d['total_bytes'] ?? 0) > 0));
        foreach ($usable as $d) {
            if (strtoupper(rtrim((string) ($d['drive'] ?? ''), ':\\/')) === 'C') {
                return $d;
            }
        }

        return $usable[0] ?? null;
    }

    /** The Visual C++ years named in a SideBySide message (Microsoft.VC80.CRT, VC90, VC100, VC110, VC120, VC140 ...). @return list<string> */
    public static function vcRuntimeYears(string $message): array
    {
        $map = ['80' => '2005', '90' => '2008', '100' => '2010', '110' => '2012', '120' => '2013', '140' => '2015-2022', '141' => '2015-2022', '142' => '2015-2022', '143' => '2015-2022'];
        $years = [];
        if (preg_match_all('/VC(80|90|100|110|120|140|141|142|143)\b/i', $message, $m) > 0) {
            foreach ($m[1] as $v) {
                $years[$map[$v]] = true;
            }
        }
        if (preg_match_all('/Microsoft\.VC(80|90|100|110|120|140|141|142|143)/i', $message, $m) > 0) {
            foreach ($m[1] as $v) {
                $years[$map[$v]] = true;
            }
        }

        return array_map('strval', array_keys($years));
    }

    /** The program file named in a SideBySide message ("Activation context generation failed for "C:\x\app.exe""), file name only. */
    public static function programFrom(string $message): ?string
    {
        if (preg_match('/for\s+"([^"]{1,300})"/i', $message, $m) === 1) {
            $name = basename(str_replace('\\', '/', $m[1]));

            return $name !== '' ? mb_substr($name, 0, 120) : null;
        }

        return null;
    }

    /** @return array{label:string,value:string} one line of facts: a translatable label and a value that is data (not translated) */
    private static function f(string $label, mixed $value): array
    {
        return ['label' => $label, 'value' => (string) $value];
    }

    /** @return list<array{label:string,value:string}> */
    private static function eventFacts(array $e): array
    {
        $out = [self::f('Event', (string) ($e['source'] ?? '').' '.(int) ($e['event_id'] ?? 0)), self::f('Times logged', (int) ($e['count'] ?? 0))];
        if (! empty($e['last_at'])) {
            $out[] = self::f('Last logged', (string) $e['last_at']);
        }

        return $out;
    }

    private static function gb(int $bytes): string
    {
        return number_format($bytes / 1073741824, 1, '.', '').' GB';
    }
}
