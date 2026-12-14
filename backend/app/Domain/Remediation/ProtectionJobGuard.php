<?php

namespace App\Domain\Remediation;

use App\Exceptions\ProtectionException;
use App\Services\Protection\ProtectionActionCatalog;
use Illuminate\Support\Facades\Log;

/**
 * Keeps Workstation Protection controls out of the generic job paths that AI output can reach.
 *
 * Protection jobs (every `protection_*` job type, `power_action`, `notify_users`, `wake_on_lan`) carry their own
 * permissions, approvals, idempotency (`command_id`) and audit trail, and are created only by ProtectionCommandService.
 * POST /api/v1/admin/jobs already refuses them (403 `protection_job_type_reserved`). This guard applies the same rule
 * to the remediation planner, the rollback endpoints and the autonomous response executor, so a recommendation, a
 * rollback hint reported by a device or a database-defined catalog action cannot create such a job by the back door.
 *
 * It also refuses, on those paths, two indirect ways of changing protection:
 *  - an `apply_policy` payload that carries `workstation_protection`, `uwf` or `reboot_restore_mode` rules (the agent
 *    applies payload rules as given), and
 *  - scripts that call the freeze tooling, the engine or storage/driver tools directly (`uwfmgr`, the UWF WMI classes,
 *    the engine service and folders, `diskpart`, `pnputil`, `devcon`).
 */
final class ProtectionJobGuard
{
    public const CODE_JOB_TYPE = 'protection_job_type_reserved';
    public const CODE_RULE_TYPE = 'protection_rule_type_reserved';
    public const CODE_TOOLING = 'protection_tooling_reserved';
    /** App Control jobs (kill switch, remove, report): only the Lockdown pages create them; AI may never enforce, remove or revert. */
    public const CODE_LOCKDOWN_JOB = 'lockdown_job_type_reserved';
    /** Patch install / policy jobs: only the Updates pages create them; AI may recommend, never approve or run. */
    public const CODE_PATCH_JOB = 'patch_job_type_reserved';
    /** Classroom jobs (lock, lab profile, exam mode): a person only. */
    public const CODE_CLASSROOM_JOB = 'classroom_job_type_reserved';

    /**
     * Policy rule types that change write-protection state; never part of an AI-proposed apply_policy payload.
     *
     * @var list<string>
     */
    public const RESERVED_RULE_TYPES = ['workstation_protection', 'uwf', 'reboot_restore_mode', 'app_control', 'device_control'];

    /**
     * Whole-word tool names and substrings (matched case-insensitively) that identify direct protection, storage or
     * driver tooling inside a script or command.
     *
     * @var list<string>
     */
    private const TOOL_WORDS = ['uwfmgr', 'diskpart', 'pnputil', 'devcon', 'bcdedit'];

    /**
     * @var list<string>
     */
    private const TOOL_SUBSTRINGS = ['uwf_', 'unifiedwritefilter', 'standardcimv2\\embedded', 'dmsfreeze', 'dms-freeze', 'dms.freeze', 'dmsnative', 'dms\\freeze'];

    public static function isReservedJobType(?string $jobType): bool
    {
        return ProtectionActionCatalog::isProtectionJobType(self::normalize($jobType));
    }

    /**
     * Returns the matched direct-tooling token when the script calls protection, storage or driver tools.
     */
    public static function toolingIn(string $script): ?string
    {
        $haystack = strtolower($script);
        if (trim($haystack) === '') {
            return null;
        }

        foreach (self::TOOL_SUBSTRINGS as $needle) {
            if (str_contains($haystack, $needle)) {
                return $needle;
            }
        }

        if (preg_match('/\b('.implode('|', array_map('preg_quote', self::TOOL_WORDS)).')(?:\.exe)?\b/i', $script, $matches) === 1) {
            return strtolower($matches[1]);
        }

        return null;
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array{code:string,message:string,details:array<string,mixed>}|null null when the job may be created
     */
    public static function violation(?string $jobType, array $payload = []): ?array
    {
        $type = self::normalize($jobType);

        // The code-signing trust job makes PCs trust a certificate: only the server's own sync creates it, never AI or a person.
        if (\App\Services\Trust\CodeSigningJobGuard::isCodeSigningJobType($type)) {
            return [
                'code' => \App\Services\Trust\CodeSigningJobGuard::CODE_RESERVED,
                'message' => 'Code-signing trust jobs are created only by the DMS server itself, never by remediation, AI or autonomous response.',
                'details' => ['job_type' => $type],
            ];
        }

        if (\App\Services\Lockdown\LockdownRules::isLockdownJobType($type)
            && ! ($type === 'app_control_revert_to_audit' && (bool) config('lockdown.ai_may_use_kill_switch', false))) {
            return [
                'code' => self::CODE_LOCKDOWN_JOB,
                'message' => 'Application control jobs are created only from the Lockdown pages by a person, never by remediation or autonomous response.',
                'details' => ['job_type' => $type],
            ];
        }

        // Patch jobs that change the device (install, Windows Update policy) are created only by a person on the Updates pages.
        if (\App\Services\Patch\PatchRules::isChangingJobType($type)) {
            return [
                'code' => self::CODE_PATCH_JOB,
                'message' => 'Installing updates is done only from the Updates pages by a person, never by remediation or autonomous response. AI may recommend updates.',
                'details' => ['job_type' => $type],
            ];
        }

        // Classroom jobs lock screens and restrict what students can use: a person (or the timetable they set up) only. AI may suggest.
        if (\App\Services\Classroom\ClassroomRules::isChangingJobType($type)) {
            return [
                'code' => self::CODE_CLASSROOM_JOB,
                'message' => 'Classroom controls (screen lock, lab profiles, exam mode) are used only from the Classroom pages by a person, never by remediation or autonomous response. AI may suggest.',
                'details' => ['job_type' => $type],
            ];
        }

        // Network scans, sweeps and SNMP polls (with credentials): a person only. AI may describe the network, never probe it.
        if (\App\Services\Network\NetworkRules::isNetworkJobType($type)) {
            return [
                'code' => 'network_probe_person_only',
                'message' => 'Network discovery, sweeps and switch polls are started only from the Network pages by a person, never by remediation, AI or autonomous response.',
                'details' => ['job_type' => $type],
            ];
        }

        // Group Policy refresh and reports run Windows tools on domain PCs: a person on the Group Policy pages only.
        if (\App\Services\GroupPolicy\GpoJobs::isGpoJobType($type)) {
            return [
                'code' => 'gpo_person_only',
                'message' => 'Group Policy refresh and reports are started only from the Group Policy pages by a person, never by remediation, AI or autonomous response.',
                'details' => ['job_type' => $type],
            ];
        }

        // Printer deployment adds and removes printers on PCs: the Printing module only, never remediation, AI or autonomous response.
        if (\App\Services\Printing\PrintingRules::isPrintJobType($type)) {
            return [
                'code' => 'print_person_only',
                'message' => 'Printer deployment is done only by the Printing module (assignments made by a person), never by remediation, AI or autonomous response.',
                'details' => ['job_type' => $type],
            ];
        }

        // Re-imaging replaces a PC's Windows: only a person on the Imaging pages, never remediation, AI or autonomous response.
        if (\App\Services\Imaging\ImageDeploymentService::isImagingJobType($type)) {
            return [
                'code' => 'imaging_person_only',
                'message' => 'Re-imaging and capture are started only from the Windows images pages by a person, never by remediation, AI or autonomous response.',
                'details' => ['job_type' => $type],
            ];
        }

        // Leaving the domain is one step of "Remove from DMS and the domain", started by a person on the device page.
        if (\App\Services\Devices\DeviceDecommissionService::isDecommissionJobType($type)) {
            return [
                'code' => 'decommission_person_only',
                'message' => 'Leaving the domain is part of "Remove from DMS and the domain", started only from the device page by a person, never by remediation, AI or autonomous response.',
                'details' => ['job_type' => $type],
            ];
        }

        // Remote support is started only by a person; AI and autonomous response never ask for, or open, a remote session.
        if (\App\Services\Remote\RemoteRules::isRemoteJobType($type)) {
            return [
                'code' => 'remote_support_person_only',
                'message' => 'Remote support sessions are started only by a person in the console, never by remediation, AI or autonomous response.',
                'details' => ['job_type' => $type],
            ];
        }

        if (self::isReservedJobType($type)) {
            return [
                'code' => self::CODE_JOB_TYPE,
                'message' => 'Protection jobs must be created through /api/v1/protection/commands, never by remediation or autonomous response.',
                'details' => ['job_type' => $type],
            ];
        }

        if ($type === 'apply_policy') {
            foreach ((array) ($payload['rules'] ?? []) as $rule) {
                $ruleType = is_array($rule) ? strtolower(trim((string) ($rule['type'] ?? ''))) : '';
                if (in_array($ruleType, self::RESERVED_RULE_TYPES, true)) {
                    return [
                        'code' => self::CODE_RULE_TYPE,
                        'message' => 'Protection policy rules cannot be delivered by remediation or autonomous response; assign the policy through the policy system.',
                        'details' => ['job_type' => $type, 'rule_type' => $ruleType],
                    ];
                }
            }
        }

        foreach (['script', 'command'] as $field) {
            $tool = is_string($payload[$field] ?? null) ? self::toolingIn($payload[$field]) : null;
            if ($tool !== null) {
                return [
                    'code' => self::CODE_TOOLING,
                    'message' => 'Scripts that call the freeze engine, the write filter or storage/driver tools are never created by remediation or autonomous response.',
                    'details' => ['job_type' => $type, 'tool' => $tool],
                ];
            }
        }

        return null;
    }

    /**
     * Refuses (403, the protection error envelope) a job a generic executor was about to create.
     *
     * @param  array<string,mixed>  $payload
     * @param  string  $path  which executor tried (for the log and the error details)
     */
    public static function assertAllowed(?string $jobType, array $payload, string $path): void
    {
        $violation = self::violation($jobType, $payload);
        if ($violation === null) {
            return;
        }

        Log::warning('Protection job guard refused a generic job.', ['path' => $path, 'code' => $violation['code']] + $violation['details']);

        throw ProtectionException::rule($violation['code'], $violation['message'], 403, $violation['details'] + ['path' => $path]);
    }

    private static function normalize(?string $jobType): string
    {
        return strtolower(trim((string) $jobType));
    }
}
