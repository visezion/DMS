<?php

namespace App\Services\Policies;

use App\Services\Printing\PointAndPrintGuard;
use Illuminate\Support\Facades\URL;

class PolicyRuleValidator
{
    public function validateRuleConfig(string $ruleType, array $config): ?string
    {
        return match ($ruleType) {
            'registry' => $this->validateRegistryRuleConfig($config),
            'firewall' => $this->validateFirewallRuleConfig($config),
            'remote_desktop' => self::remoteDesktopError($config),
            'dns' => $this->validateDnsRuleConfig($config),
            'network_adapter' => $this->validateNetworkAdapterRuleConfig($config),
            'time' => $this->validateTimeRuleConfig($config),
            'bitlocker' => $this->validateBitlockerRuleConfig($config),
            'local_group' => $this->validateLocalGroupRuleConfig($config),
            'windows_update' => $this->validateWindowsUpdateRuleConfig($config),
            'scheduled_task' => $this->validateScheduledTaskRuleConfig($config),
            'command' => $this->validateCommandRuleConfig($config),
            'baseline_profile' => $this->validateBaselineProfileRuleConfig($config),
            'reboot_restore_mode' => $this->validateRebootRestoreModeRuleConfig($config),
            'uwf' => $this->validateUwfRuleConfig($config),
            'workstation_protection' => app(\App\Services\Protection\WorkstationProtectionRuleValidator::class)->firstError($config),
            'app_control', 'device_control' => \App\Services\Lockdown\LockdownRules::firstError($ruleType, $config),
            default => 'Unsupported rule type.',
        };
    }

    /**
     * remote_desktop: {"enabled": true|false, "allow_from": ["localsubnet" | IP | CIDR | a-b range, ...]} (the agent checks the same).
     * "any" and /0 are refused: the rule exists so that Remote Desktop is reachable from the admins' network, not from everywhere.
     */
    public static function remoteDesktopError(array $config): ?string
    {
        $unknown = array_diff(array_keys($config), ['enabled', 'allow_from']);
        if ($unknown !== []) {
            return 'Remote Desktop rules only take "enabled" and "allow_from".';
        }
        if (array_key_exists('enabled', $config) && ! is_bool($config['enabled'])) {
            return 'Remote Desktop "enabled" must be true or false.';
        }
        if (! array_key_exists('allow_from', $config) || $config['allow_from'] === null) {
            return null;
        }
        $list = $config['allow_from'];
        if (! is_array($list) || ! array_is_list($list) || $list === [] || count($list) > 32) {
            return 'Remote Desktop "allow_from" must be a list of 1 to 32 entries, for example ["localsubnet"] or ["10.20.0.0/16"].';
        }
        foreach ($list as $entry) {
            if (! is_string($entry) || ! self::remoteDesktopAddress(trim($entry))) {
                return 'Remote Desktop "allow_from" takes localsubnet, IP addresses, CIDR blocks (for example 10.20.0.0/16) and ranges (10.0.0.1-10.0.0.50). "any" and /0 are not allowed.';
            }
        }

        return null;
    }

    private static function remoteDesktopAddress(string $value): bool
    {
        if (strcasecmp($value, 'localsubnet') === 0) {
            return true;
        }
        if (str_contains($value, '/')) {
            [$ip, $prefix] = explode('/', $value, 2);
            if (filter_var($ip, FILTER_VALIDATE_IP) === false || preg_match('/^[0-9]{1,3}$/D', $prefix) !== 1) {
                return false;
            }
            $max = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? 128 : 32;

            return (int) $prefix >= 1 && (int) $prefix <= $max;
        }
        if (str_contains($value, '-')) {
            [$from, $to] = explode('-', $value, 2);
            $v6 = fn (string $ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;

            return filter_var($from, FILTER_VALIDATE_IP) !== false && filter_var($to, FILTER_VALIDATE_IP) !== false && $v6($from) === $v6($to);
        }

        return filter_var($value, FILTER_VALIDATE_IP) !== false;
    }

    private function validateBaselineProfileRuleConfig(array $config): ?string
    {
        $listChecks = [
            'critical_files',
            'registry_values',
            'services',
            'installed_packages',
            'remediation_rules',
            'remove_rules',
        ];
        foreach ($listChecks as $listKey) {
            if (array_key_exists($listKey, $config) && ! is_array($config[$listKey])) {
                return sprintf('Baseline profile "%s" must be an array.', $listKey);
            }
        }

        if (array_key_exists('auto_remediate', $config) && ! is_bool($config['auto_remediate'])) {
            return 'Baseline profile "auto_remediate" must be true/false.';
        }

        foreach (($config['critical_files'] ?? []) as $idx => $fileCheck) {
            if (! is_array($fileCheck)) {
                return sprintf('Baseline critical_files[%d] must be an object.', $idx);
            }
            $path = trim((string) ($fileCheck['path'] ?? ''));
            if ($path === '') {
                return sprintf('Baseline critical_files[%d] requires non-empty "path".', $idx);
            }
            if (array_key_exists('sha256', $fileCheck)) {
                $sha = strtolower(trim((string) $fileCheck['sha256']));
                if ($sha !== '' && ! preg_match('/^[a-f0-9]{64}$/', $sha)) {
                    return sprintf('Baseline critical_files[%d].sha256 must be 64 hex chars.', $idx);
                }
            }
            if (array_key_exists('exists', $fileCheck) && ! is_bool($fileCheck['exists'])) {
                return sprintf('Baseline critical_files[%d].exists must be true/false.', $idx);
            }
        }

        foreach (($config['registry_values'] ?? []) as $idx => $regCheck) {
            if (! is_array($regCheck)) {
                return sprintf('Baseline registry_values[%d] must be an object.', $idx);
            }
            $error = $this->validateRegistryRuleConfig($regCheck, true);
            if ($error !== null) {
                return sprintf('Baseline registry_values[%d] invalid: %s', $idx, $error);
            }
        }

        foreach (($config['services'] ?? []) as $idx => $serviceCheck) {
            if (! is_array($serviceCheck)) {
                return sprintf('Baseline services[%d] must be an object.', $idx);
            }
            $name = trim((string) ($serviceCheck['name'] ?? ''));
            if ($name === '') {
                return sprintf('Baseline services[%d] requires non-empty "name".', $idx);
            }
            if (array_key_exists('status', $serviceCheck)) {
                $status = strtolower(trim((string) $serviceCheck['status']));
                if (! in_array($status, ['running', 'stopped', 'paused'], true)) {
                    return sprintf('Baseline services[%d].status must be running, stopped, or paused.', $idx);
                }
            }
            if (array_key_exists('start_mode', $serviceCheck)) {
                $startMode = strtolower(trim((string) $serviceCheck['start_mode']));
                if (! in_array($startMode, ['auto', 'automatic', 'manual', 'disabled', 'delayed-auto'], true)) {
                    return sprintf('Baseline services[%d].start_mode must be auto/automatic/manual/disabled/delayed-auto.', $idx);
                }
            }
            if (array_key_exists('ensure', $serviceCheck)) {
                $ensure = strtolower(trim((string) $serviceCheck['ensure']));
                if (! in_array($ensure, ['present', 'absent'], true)) {
                    return sprintf('Baseline services[%d].ensure must be present or absent.', $idx);
                }
            }
        }

        foreach (($config['installed_packages'] ?? []) as $idx => $pkgCheck) {
            if (! is_array($pkgCheck)) {
                return sprintf('Baseline installed_packages[%d] must be an object.', $idx);
            }
            $name = trim((string) ($pkgCheck['name'] ?? ''));
            if ($name === '') {
                return sprintf('Baseline installed_packages[%d] requires non-empty "name".', $idx);
            }
            if (array_key_exists('ensure', $pkgCheck)) {
                $ensure = strtolower(trim((string) $pkgCheck['ensure']));
                if (! in_array($ensure, ['present', 'absent'], true)) {
                    return sprintf('Baseline installed_packages[%d].ensure must be present or absent.', $idx);
                }
            }
            if (array_key_exists('match', $pkgCheck)) {
                $matchMode = strtolower(trim((string) $pkgCheck['match']));
                if (! in_array($matchMode, ['contains', 'exact'], true)) {
                    return sprintf('Baseline installed_packages[%d].match must be contains or exact.', $idx);
                }
            }
        }

        $nestedChecks = [
            'remediation_rules' => 'remediation rule',
            'remove_rules' => 'remove rule',
        ];
        foreach ($nestedChecks as $nestedKey => $label) {
            foreach (($config[$nestedKey] ?? []) as $idx => $nestedRule) {
                if (! is_array($nestedRule)) {
                    return sprintf('Baseline %s[%d] must be an object.', $nestedKey, $idx);
                }
                $nestedType = strtolower(trim((string) ($nestedRule['type'] ?? '')));
                if ($nestedType === '' || in_array($nestedType, ['baseline_profile', 'reboot_restore_mode'], true)) {
                    return sprintf('Baseline %s[%d] has invalid nested rule type.', $nestedKey, $idx);
                }
                $nestedConfig = is_array($nestedRule['config'] ?? null) ? $nestedRule['config'] : [];
                if ($nestedConfig === []) {
                    return sprintf('Baseline %s[%d] requires non-empty config.', $nestedKey, $idx);
                }
                $nestedError = $this->validateRuleConfig($nestedType, $nestedConfig);
                if ($nestedError !== null) {
                    return sprintf('Baseline %s[%d] invalid: %s', $nestedKey, $idx, $nestedError);
                }
            }
        }

        return null;
    }

    /**
     * Profiles of the reboot_restore_mode rule that this console shows and accepts for new rules.
     */
    private const REBOOT_RESTORE_PROFILES = ['lab_fast', 'full_restore_fast', 'school_fast'];

    /**
     * A retired profile name that older policies may still carry. It keeps working exactly like the neutral name it maps
     * to, but it is never shown or offered.
     */
    private const REBOOT_RESTORE_PROFILE_ALIASES = ['deepfreeze_fast' => 'full_restore_fast'];

    public function isRebootRestoreProfile(string $profile): bool
    {
        $profile = strtolower(trim($profile));

        return in_array(self::REBOOT_RESTORE_PROFILE_ALIASES[$profile] ?? $profile, self::REBOOT_RESTORE_PROFILES, true);
    }

    private function validateRebootRestoreModeRuleConfig(array $config): ?string
    {
        if (array_key_exists('profile', $config)) {
            $profile = strtolower(trim((string) $config['profile']));
            if (! $this->isRebootRestoreProfile($profile)) {
                return 'Reboot restore mode "profile" must be one of: '.implode(', ', self::REBOOT_RESTORE_PROFILES).'.';
            }
        }
        if (array_key_exists('enabled', $config) && ! is_bool($config['enabled'])) {
            return 'Reboot restore mode "enabled" must be true/false.';
        }
        if (array_key_exists('persistent', $config) && ! is_bool($config['persistent'])) {
            return 'Reboot restore mode "persistent" must be true/false.';
        }
        if (array_key_exists('remove_pending', $config) && ! is_bool($config['remove_pending'])) {
            return 'Reboot restore mode "remove_pending" must be true/false.';
        }
        if (array_key_exists('reboot_now', $config) && ! is_bool($config['reboot_now'])) {
            return 'Reboot restore mode "reboot_now" must be true/false.';
        }
        foreach (['clean_downloads', 'clean_desktop', 'clean_documents', 'clean_user_temp', 'clean_windows_temp', 'clean_recycle_bin', 'clean_dms_staging'] as $boolKey) {
            if (array_key_exists($boolKey, $config) && ! is_bool($config[$boolKey])) {
                return sprintf('Reboot restore mode "%s" must be true/false.', $boolKey);
            }
        }

        $ensure = strtolower(trim((string) ($config['ensure'] ?? 'present')));
        if (! in_array($ensure, ['present', 'absent'], true)) {
            return 'Reboot restore mode "ensure" must be present or absent.';
        }

        if (array_key_exists('reboot_command', $config) && trim((string) $config['reboot_command']) === '') {
            return 'Reboot restore mode "reboot_command" cannot be empty when provided.';
        }

        $manifest = null;
        if (isset($config['manifest'])) {
            if (! is_array($config['manifest'])) {
                return 'Reboot restore mode "manifest" must be a JSON object.';
            }
            $manifest = $config['manifest'];
        } else {
            $manifest = [];
            foreach (['steps', 'restore_steps', 'cleanup_paths'] as $key) {
                if (array_key_exists($key, $config)) {
                    $manifest[$key] = $config[$key];
                }
            }
        }

        foreach (['steps', 'restore_steps', 'cleanup_paths'] as $listKey) {
            if (array_key_exists($listKey, $manifest) && ! is_array($manifest[$listKey])) {
                return sprintf('Reboot restore mode "%s" must be an array.', $listKey);
            }
        }

        foreach (($manifest['cleanup_paths'] ?? []) as $idx => $path) {
            if (! is_string($path) || trim($path) === '') {
                return sprintf('Reboot restore mode cleanup_paths[%d] must be a non-empty string.', $idx);
            }
        }

        foreach (['steps', 'restore_steps'] as $stepsKey) {
            foreach (($manifest[$stepsKey] ?? []) as $idx => $step) {
                if (! is_array($step)) {
                    return sprintf('Reboot restore mode %s[%d] must be an object.', $stepsKey, $idx);
                }
                $type = strtolower(trim((string) ($step['type'] ?? '')));
                if ($type === '') {
                    $type = array_key_exists('script', $step) ? 'shell' : 'process';
                }
                if (! in_array($type, ['shell', 'run_command', 'process', 'command', 'delete_path'], true)) {
                    return sprintf('Reboot restore mode %s[%d] has unsupported type.', $stepsKey, $idx);
                }
                if (in_array($type, ['shell', 'run_command'], true) && trim((string) ($step['script'] ?? '')) === '') {
                    return sprintf('Reboot restore mode %s[%d] shell step requires non-empty "script".', $stepsKey, $idx);
                }
                if (in_array($type, ['process', 'command'], true) && trim((string) ($step['path'] ?? '')) === '') {
                    return sprintf('Reboot restore mode %s[%d] process step requires non-empty "path".', $stepsKey, $idx);
                }
                if ($type === 'delete_path' && trim((string) ($step['path'] ?? '')) === '') {
                    return sprintf('Reboot restore mode %s[%d] delete_path step requires non-empty "path".', $stepsKey, $idx);
                }
            }
        }

        $enabled = ! array_key_exists('enabled', $config) || (bool) $config['enabled'];
        $persistent = ! array_key_exists('persistent', $config) || (bool) $config['persistent'];
        if ($ensure === 'present' && $enabled && $persistent) {
            $hasActions = ! empty($manifest['cleanup_paths'] ?? [])
                || ! empty($manifest['steps'] ?? [])
                || ! empty($manifest['restore_steps'] ?? []);
            $hasProfile = $this->isRebootRestoreProfile((string) ($config['profile'] ?? ''));
            if (! $hasActions && ! $hasProfile) {
                return 'Reboot restore mode requires at least one action in manifest (steps, restore_steps, or cleanup_paths).';
            }
        }

        return null;
    }

    private function validateUwfRuleConfig(array $config): ?string
    {
        $ensure = strtolower(trim((string) ($config['ensure'] ?? 'present')));
        if (! in_array($ensure, ['present', 'absent'], true)) {
            return 'UWF "ensure" must be present or absent.';
        }

        foreach (['enable_feature', 'enable_filter', 'protect_volume', 'reboot_now', 'dry_run', 'reboot_if_pending'] as $boolKey) {
            if (array_key_exists($boolKey, $config) && ! is_bool($config[$boolKey])) {
                return sprintf('UWF "%s" must be true/false.', $boolKey);
            }
        }

        if (array_key_exists('max_reboot_attempts', $config)) {
            if (! is_int($config['max_reboot_attempts'])) {
                return 'UWF "max_reboot_attempts" must be an integer.';
            }
            if ($config['max_reboot_attempts'] < 1 || $config['max_reboot_attempts'] > 10) {
                return 'UWF "max_reboot_attempts" must be between 1 and 10.';
            }
        }

        if (array_key_exists('reboot_cooldown_minutes', $config)) {
            if (! is_int($config['reboot_cooldown_minutes'])) {
                return 'UWF "reboot_cooldown_minutes" must be an integer.';
            }
            if ($config['reboot_cooldown_minutes'] < 1 || $config['reboot_cooldown_minutes'] > 240) {
                return 'UWF "reboot_cooldown_minutes" must be between 1 and 240.';
            }
        }

        if (array_key_exists('volume', $config)) {
            $volume = trim((string) $config['volume']);
            if ($volume === '') {
                return 'UWF "volume" cannot be empty when provided.';
            }
        }

        if (array_key_exists('reboot_command', $config)) {
            $rebootCommand = trim((string) $config['reboot_command']);
            if ($rebootCommand === '') {
                return 'UWF "reboot_command" cannot be empty when provided.';
            }
            if (! $this->isValidUwfRebootCommand($rebootCommand)) {
                return 'UWF "reboot_command" is invalid. Use a valid reboot command (example: shutdown.exe /r /t 0 or shutdown.exe /r /t 30 /c "Enabling UWF protection").';
            }
        }

        foreach (['file_exclusions', 'registry_exclusions'] as $listKey) {
            if (! array_key_exists($listKey, $config)) {
                continue;
            }
            if (! is_array($config[$listKey])) {
                return sprintf('UWF "%s" must be an array of non-empty strings.', $listKey);
            }
            foreach ($config[$listKey] as $idx => $item) {
                if (! is_string($item) || trim($item) === '') {
                    return sprintf('UWF "%s[%d]" must be a non-empty string.', $listKey, $idx);
                }
            }
        }

        if (array_key_exists('fail_on_unsupported_edition', $config) && ! is_bool($config['fail_on_unsupported_edition'])) {
            return 'UWF "fail_on_unsupported_edition" must be true/false.';
        }

        if (array_key_exists('overlay_type', $config)) {
            $overlayType = strtolower(trim((string) $config['overlay_type']));
            if (! in_array($overlayType, ['ram', 'disk'], true)) {
                return 'UWF "overlay_type" must be ram or disk.';
            }
        }

        foreach ([
            'overlay_max_size_mb' => ['min' => 128, 'max' => 1048576],
            'overlay_warning_threshold_mb' => ['min' => 64, 'max' => 1048576],
            'overlay_critical_threshold_mb' => ['min' => 64, 'max' => 1048576],
        ] as $overlayKey => $range) {
            if (! array_key_exists($overlayKey, $config)) {
                continue;
            }
            if (! is_int($config[$overlayKey])) {
                return sprintf('UWF "%s" must be an integer.', $overlayKey);
            }
            if ($config[$overlayKey] < $range['min'] || $config[$overlayKey] > $range['max']) {
                return sprintf('UWF "%s" must be between %d and %d.', $overlayKey, $range['min'], $range['max']);
            }
        }

        $overlayWarn = array_key_exists('overlay_warning_threshold_mb', $config) ? (int) $config['overlay_warning_threshold_mb'] : null;
        $overlayCritical = array_key_exists('overlay_critical_threshold_mb', $config) ? (int) $config['overlay_critical_threshold_mb'] : null;
        if ($overlayWarn !== null && $overlayCritical !== null && $overlayCritical <= $overlayWarn) {
            return 'UWF "overlay_critical_threshold_mb" must be greater than "overlay_warning_threshold_mb".';
        }

        return null;
    }

    private function isValidUwfRebootCommand(string $command): bool
    {
        $normalized = strtolower(trim($command));
        if ($normalized === '') {
            return false;
        }

        // Allow non-shutdown custom commands. We only enforce strict checks for shutdown syntax.
        if (! str_contains($normalized, 'shutdown')) {
            return true;
        }

        // If /c is present, Windows requires a non-empty comment string.
        if (! preg_match('/(?:^|\s)\/c(?:\s+|$)/i', $command)) {
            return true;
        }

        return (bool) preg_match('/(?:^|\s)\/c\s+(?:"[^"]+"|\S.*)$/i', $command);
    }

    private function validateCommandRuleConfig(array $config): ?string
    {
        $command = trim((string) ($config['command'] ?? ''));
        if ($command === '') {
            return 'Command rule requires non-empty "command".';
        }

        if (array_key_exists('run_as', $config)) {
            $runAs = strtolower(trim((string) $config['run_as']));
            if (! in_array($runAs, ['default', 'elevated', 'system'], true)) {
                return 'Command rule "run_as" must be default, elevated, or system.';
            }
        }

        if (array_key_exists('timeout_seconds', $config)) {
            if (! is_int($config['timeout_seconds'])) {
                return 'Command rule "timeout_seconds" must be an integer.';
            }
            if ($config['timeout_seconds'] < 30 || $config['timeout_seconds'] > 3600) {
                return 'Command rule "timeout_seconds" must be between 30 and 3600.';
            }
        }

        return app(PolicyCommandClassifier::class)->parameterError([['type' => 'command', 'config' => $config]]);
    }

    private function validateRegistryRuleConfig(array $config, bool $checkOnly = false): ?string
    {
        $path = trim((string) ($config['path'] ?? ''));
        $name = trim((string) ($config['name'] ?? ''));
        $type = strtoupper(trim((string) ($config['type'] ?? '')));
        $ensure = strtolower(trim((string) ($config['ensure'] ?? 'present')));
        if ($path === '' || $name === '') {
            return 'Registry rule requires non-empty "path" and "name".';
        }
        if (! in_array($type, ['DWORD', 'QWORD', 'STRING', 'EXPANDSTRING', 'MULTISTRING', 'BINARY'], true)) {
            return 'Registry rule "type" must be one of DWORD, QWORD, STRING, EXPANDSTRING, MULTISTRING, BINARY.';
        }
        if ($ensure !== '' && ! in_array($ensure, ['present', 'absent'], true)) {
            return 'Registry rule "ensure" must be "present" or "absent".';
        }
        if ($ensure === 'absent') {
            return null;
        }
        if (! array_key_exists('value', $config)) {
            return 'Registry rule requires "value".';
        }

        // Baseline registry_values only compare the PC with an expected value and never write, so they may describe a weakened state.
        // Nested remediation/remove rules go through validateRuleConfig and are guarded as normal registry rules.
        if ($checkOnly) {
            return null;
        }

        return PointAndPrintGuard::violation($path, $name, $config['value'], $ensure);
    }

    private function validateFirewallRuleConfig(array $config): ?string
    {
        if (array_key_exists('enabled', $config) && ! is_bool($config['enabled'])) {
            return 'Firewall rule "enabled" must be true/false.';
        }
        if (array_key_exists('state', $config)) {
            $state = strtolower(trim((string) $config['state']));
            if (! in_array($state, ['on', 'off'], true)) {
                return 'Firewall rule "state" must be "on" or "off".';
            }
        }
        if (array_key_exists('profiles', $config)) {
            if (! is_array($config['profiles'])) {
                return 'Firewall rule "profiles" must be an array.';
            }
            $allowed = ['domain', 'private', 'public'];
            foreach ($config['profiles'] as $profile) {
                if (! in_array(strtolower((string) $profile), $allowed, true)) {
                    return 'Firewall rule profiles only allow: domain, private, public.';
                }
            }
        }
        if (array_key_exists('rules', $config)) {
            if (! is_array($config['rules'])) {
                return 'Firewall rule "rules" must be an array.';
            }
            foreach ($config['rules'] as $rule) {
                if (! is_array($rule)) {
                    return 'Firewall rule entry must be an object.';
                }
                $ensure = strtolower(trim((string) ($rule['ensure'] ?? 'present')));
                if (! in_array($ensure, ['present', 'absent'], true)) {
                    return 'Firewall rule entry "ensure" must be "present" or "absent".';
                }
                $name = trim((string) ($rule['name'] ?? ''));
                if ($name === '') {
                    return 'Firewall rule entry requires non-empty "name".';
                }
                // The agent passes these values to netsh inside one command line: a quote would end the value and add arguments.
                if (strlen($name) > 200 || preg_match('/["\x00-\x1f]/', $name) === 1) {
                    return 'Firewall rule entry "name" must be at most 200 characters without quotes or control characters.';
                }
                if ($ensure === 'absent') {
                    continue;
                }
                $protocol = strtolower(trim((string) ($rule['protocol'] ?? 'any')));
                if (preg_match('/^(any|tcp|udp|icmpv4|icmpv6|\d{1,3})$/', $protocol) !== 1 || (ctype_digit($protocol) && (int) $protocol > 255)) {
                    return 'Firewall rule entry "protocol" must be any, tcp, udp, icmpv4, icmpv6 or a protocol number (0-255).';
                }
                foreach (['local_port', 'remote_port'] as $portKey) {
                    $port = trim((string) ($rule[$portKey] ?? 'any'));
                    if (preg_match('/^(any|RPC|RPC-EPMap|IPHTTPS|Teredo|\d{1,5}(-\d{1,5})?(,\d{1,5}(-\d{1,5})?)*)$/i', $port) !== 1) {
                        return sprintf('Firewall rule entry "%s" must be any, a port, a range (1000-2000) or a comma list.', $portKey);
                    }
                }
                $profile = strtolower(trim((string) ($rule['profile'] ?? 'any')));
                if (preg_match('/^(any|(domain|private|public)(,(domain|private|public))*)$/', $profile) !== 1) {
                    return 'Firewall rule entry "profile" must be any, or domain, private and/or public separated by commas.';
                }
                $program = trim((string) ($rule['program'] ?? ''));
                if (strlen($program) > 260 || preg_match('/["\x00-\x1f]/', $program) === 1) {
                    return 'Firewall rule entry "program" must be a path of at most 260 characters without quotes.';
                }
                $direction = strtolower(trim((string) ($rule['direction'] ?? 'in')));
                if (! in_array($direction, ['in', 'out'], true)) {
                    return 'Firewall rule entry "direction" must be "in" or "out".';
                }
                $action = strtolower(trim((string) ($rule['action'] ?? 'allow')));
                if (! in_array($action, ['allow', 'block'], true)) {
                    return 'Firewall rule entry "action" must be "allow" or "block".';
                }
            }
        }
        return null;
    }

    private function validateDnsRuleConfig(array $config): ?string
    {
        $selectorError = $this->validateNetworkSelectorConfig($config);
        if ($selectorError !== null) {
            return $selectorError;
        }

        $mode = strtolower(trim((string) ($config['mode'] ?? 'static')));
        if (! in_array($mode, ['static', 'automatic'], true)) {
            return 'DNS rule "mode" must be "static" or "automatic".';
        }

        if (array_key_exists('dry_run', $config) && ! is_bool($config['dry_run'])) {
            return 'DNS rule "dry_run" must be true/false.';
        }

        $servers = $config['servers'] ?? null;
        if ($mode === 'static') {
            if (! is_array($servers) || $servers === []) {
                return 'DNS rule requires non-empty "servers" array when mode=static.';
            }

            foreach ($servers as $idx => $server) {
                $value = trim((string) $server);
                if ($value === '' || ! $this->isValidIpv4Address($value)) {
                    return sprintf('DNS rule servers[%d] must be a valid IPv4 address.', $idx);
                }
            }

            return null;
        }

        if ($servers !== null && (! is_array($servers) || count($servers) > 0)) {
            return 'DNS rule "servers" must be omitted or empty when mode=automatic.';
        }

        return null;
    }

    private function validateNetworkAdapterRuleConfig(array $config): ?string
    {
        $selectorError = $this->validateNetworkSelectorConfig($config);
        if ($selectorError !== null) {
            return $selectorError;
        }

        $mode = strtolower(trim((string) ($config['ipv4_mode'] ?? '')));
        if (! in_array($mode, ['dhcp', 'static'], true)) {
            return 'Network adapter rule "ipv4_mode" must be "dhcp" or "static".';
        }

        if (array_key_exists('dry_run', $config) && ! is_bool($config['dry_run'])) {
            return 'Network adapter rule "dry_run" must be true/false.';
        }

        if ($mode === 'dhcp') {
            if (array_key_exists('address', $config) || array_key_exists('prefix_length', $config) || array_key_exists('gateway', $config)) {
                return 'Network adapter rule address/prefix_length/gateway must be omitted when ipv4_mode=dhcp.';
            }

            return null;
        }

        $address = trim((string) ($config['address'] ?? ''));
        if ($address === '' || ! $this->isValidIpv4Address($address)) {
            return 'Network adapter rule requires valid IPv4 "address" when ipv4_mode=static.';
        }

        if (! array_key_exists('prefix_length', $config) || ! is_int($config['prefix_length'])) {
            return 'Network adapter rule requires integer "prefix_length" when ipv4_mode=static.';
        }
        $prefixLength = (int) $config['prefix_length'];
        if ($prefixLength < 1 || $prefixLength > 32) {
            return 'Network adapter rule "prefix_length" must be between 1 and 32.';
        }

        if (array_key_exists('gateway', $config)) {
            $gateway = trim((string) $config['gateway']);
            if ($gateway !== '' && ! $this->isValidIpv4Address($gateway)) {
                return 'Network adapter rule "gateway" must be a valid IPv4 address when provided.';
            }
        }

        return null;
    }

    private function validateTimeRuleConfig(array $config): ?string
    {
        $timezone = trim((string) ($config['timezone'] ?? ''));
        $hasTimezone = array_key_exists('timezone', $config);
        if ($hasTimezone && $timezone === '') {
            return 'Time rule "timezone" cannot be empty when provided.';
        }

        $syncMode = strtolower(trim((string) ($config['sync_mode'] ?? '')));
        $allowedModes = ['manual', 'domhier', 'nt5ds', 'all', 'auto', 'automatic'];
        if ($syncMode !== '' && ! in_array($syncMode, $allowedModes, true)) {
            return 'Time rule "sync_mode" must be manual, domhier, nt5ds, all, auto, or automatic.';
        }

        $ntpServers = $config['ntp_servers'] ?? null;
        if ($ntpServers !== null && ! is_array($ntpServers)) {
            return 'Time rule "ntp_servers" must be an array.';
        }

        $normalizedServers = [];
        if (is_array($ntpServers)) {
            foreach ($ntpServers as $idx => $server) {
                $value = trim((string) $server);
                if ($value === '') {
                    return sprintf('Time rule ntp_servers[%d] cannot be empty.', $idx);
                }
                $normalizedServers[] = $value;
            }
        }

        $hasServers = $normalizedServers !== [];
        if ($syncMode === 'manual' && ! $hasServers) {
            return 'Time rule "ntp_servers" is required when sync_mode is manual.';
        }
        if ($syncMode !== '' && $syncMode !== 'manual' && $hasServers) {
            return 'Time rule "ntp_servers" is only allowed with sync_mode=manual.';
        }

        if (! $hasTimezone && $syncMode === '' && ! $hasServers) {
            return 'Time rule requires timezone and/or ntp settings.';
        }

        if (array_key_exists('resync', $config) && ! is_bool($config['resync'])) {
            return 'Time rule "resync" must be true/false.';
        }
        if (array_key_exists('dry_run', $config) && ! is_bool($config['dry_run'])) {
            return 'Time rule "dry_run" must be true/false.';
        }

        return null;
    }

    private function validateNetworkSelectorConfig(array $config): ?string
    {
        $selectorCount = 0;

        $alias = trim((string) ($config['interface_alias'] ?? ''));
        if ($alias !== '') {
            $selectorCount++;
        }

        if (array_key_exists('interface_index', $config)) {
            if (! is_int($config['interface_index']) || (int) $config['interface_index'] < 1) {
                return 'Network rule "interface_index" must be a positive integer.';
            }
            $selectorCount++;
        }

        $description = trim((string) ($config['interface_description'] ?? ''));
        if ($description !== '') {
            $selectorCount++;
        }

        if ($selectorCount === 0) {
            return 'Network rule requires exactly one selector: interface_alias, interface_index, or interface_description.';
        }

        if ($selectorCount > 1) {
            return 'Network rule selector must use only one of interface_alias, interface_index, or interface_description.';
        }

        return null;
    }

    private function isValidIpv4Address(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    private function validateBitlockerRuleConfig(array $config): ?string
    {
        $drive = trim((string) ($config['drive'] ?? ''));
        if ($drive === '') {
            return 'BitLocker rule requires "drive" (for example C:).';
        }
        if (array_key_exists('required', $config) && ! is_bool($config['required'])) {
            return 'BitLocker rule "required" must be true/false.';
        }
        if (array_key_exists('auto_enable', $config) && ! is_bool($config['auto_enable'])) {
            return 'BitLocker rule "auto_enable" must be true/false.';
        }
        return null;
    }

    private function validateLocalGroupRuleConfig(array $config): ?string
    {
        $group = trim((string) ($config['group'] ?? ''));
        if ($group === '') {
            return 'Local group rule requires "group".';
        }
        if (! array_key_exists('allowed_members', $config) || ! is_array($config['allowed_members'])) {
            return 'Local group rule requires "allowed_members" array.';
        }
        foreach ($config['allowed_members'] as $member) {
            if (trim((string) $member) === '') {
                return 'Local group rule "allowed_members" cannot contain empty values.';
            }
            // Members not in the list are removed, so an unedited example would take admin rights away from everyone.
            if (str_starts_with(strtoupper(trim((string) $member)), 'CHANGE-ME\\')) {
                return 'Local group rule "allowed_members" still contains the example "'.trim((string) $member).'": replace it with a real account or group before using this rule.';
            }
        }
        return null;
    }

    private function validateWindowsUpdateRuleConfig(array $config): ?string
    {
        $start = $config['active_hours_start'] ?? null;
        $end = $config['active_hours_end'] ?? null;
        if (! is_int($start) || $start < 0 || $start > 23) {
            return 'Windows Update rule "active_hours_start" must be an integer from 0 to 23.';
        }
        if (! is_int($end) || $end < 0 || $end > 23) {
            return 'Windows Update rule "active_hours_end" must be an integer from 0 to 23.';
        }
        if ($start === $end) {
            return 'Windows Update active hours start/end cannot be equal.';
        }
        if (array_key_exists('force_install_window', $config)) {
            $window = trim((string) $config['force_install_window']);
            if ($window !== '' && ! preg_match('/^\d{2}:\d{2}-\d{2}:\d{2}$/', $window)) {
                return 'Windows Update "force_install_window" must be HH:MM-HH:MM.';
            }
        }
        if (array_key_exists('pause_updates_days', $config)) {
            $days = $config['pause_updates_days'];
            if (! is_int($days) || $days < 0 || $days > 35) {
                return 'Windows Update "pause_updates_days" must be an integer from 0 to 35.';
            }
        }
        if (array_key_exists('au_options', $config)) {
            $opt = $config['au_options'];
            if (! is_int($opt) || ! in_array($opt, [2, 3, 4, 5], true)) {
                return 'Windows Update "au_options" must be one of 2, 3, 4, 5.';
            }
        }
        if (array_key_exists('no_auto_reboot_with_logged_on_users', $config) && ! is_bool($config['no_auto_reboot_with_logged_on_users'])) {
            return 'Windows Update "no_auto_reboot_with_logged_on_users" must be true/false.';
        }
        if (array_key_exists('update_source', $config)) {
            $source = strtolower(trim((string) $config['update_source']));
            if (! in_array($source, ['microsoft', 'wsus'], true)) {
                return 'Windows Update "update_source" must be microsoft or wsus.';
            }

            $wsusServer = trim((string) ($config['wsus_server'] ?? ''));
            $wsusStatus = trim((string) ($config['wsus_status_server'] ?? ''));
            $targetGroup = trim((string) ($config['target_group'] ?? ''));

            if ($source === 'wsus') {
                if ($wsusServer === '') {
                    return 'Windows Update requires "wsus_server" when update_source=wsus.';
                }
                if (! $this->isValidHttpUrl($wsusServer)) {
                    return 'Windows Update "wsus_server" must be a valid http(s) URL.';
                }
                if ($wsusStatus !== '' && ! $this->isValidHttpUrl($wsusStatus)) {
                    return 'Windows Update "wsus_status_server" must be a valid http(s) URL.';
                }
                if ($targetGroup !== '' && ! preg_match('/^[^\\x00-\\x1f]{1,128}$/', $targetGroup)) {
                    return 'Windows Update "target_group" must be 1-128 characters.';
                }
            } else {
                if ($wsusServer !== '' || $wsusStatus !== '' || $targetGroup !== '') {
                    return 'Windows Update WSUS fields must be empty when update_source=microsoft.';
                }
            }
        } else {
            if (array_key_exists('wsus_server', $config) || array_key_exists('wsus_status_server', $config) || array_key_exists('target_group', $config)) {
                return 'Windows Update requires "update_source" when WSUS fields are provided.';
            }
        }
        if (array_key_exists('enable_target_group', $config) && ! is_bool($config['enable_target_group'])) {
            return 'Windows Update "enable_target_group" must be true/false.';
        }
        if (array_key_exists('block_internet_updates', $config) && ! is_bool($config['block_internet_updates'])) {
            return 'Windows Update "block_internet_updates" must be true/false.';
        }
        return null;
    }

    private function isValidHttpUrl(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }
        $parts = parse_url($value);
        if (! is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return false;
        }
        return isset($parts['host']) && $parts['host'] !== '';
    }

    private function validateScheduledTaskRuleConfig(array $config): ?string
    {
        $taskName = trim((string) ($config['task_name'] ?? ''));
        if ($taskName === '') {
            return 'Scheduled task rule requires "task_name".';
        }

        $ensure = strtolower(trim((string) ($config['ensure'] ?? 'present')));
        if (! in_array($ensure, ['present', 'absent'], true)) {
            return 'Scheduled task rule "ensure" must be "present" or "absent".';
        }
        if ($ensure === 'absent') {
            return null;
        }

        $schedule = strtolower(trim((string) ($config['schedule'] ?? 'daily')));
        if (! in_array($schedule, ['daily', 'weekly', 'hourly', 'onstart', 'onlogon'], true)) {
            return 'Scheduled task rule "schedule" must be daily, weekly, hourly, onstart, or onlogon.';
        }

        $command = trim((string) ($config['command'] ?? ''));
        if ($command === '') {
            return 'Scheduled task rule requires non-empty "command" when ensure=present.';
        }
        // The agent creates the task with schtasks, whose /TR value is limited to 261 characters.
        if (strlen($command) > 261) {
            return 'Scheduled task rule "command" is '.strlen($command).' characters; Windows accepts at most 261. Shorten it or put it in a script file.';
        }

        $time = trim((string) ($config['time'] ?? ''));
        if (! in_array($schedule, ['onstart', 'onlogon'], true)) {
            if ($time === '' || ! preg_match('/^\d{2}:\d{2}$/', $time)) {
                return 'Scheduled task rule requires "time" in HH:MM format for the selected schedule.';
            }
        }
        return null;
    }
}
