<?php

namespace App\Services\Lockdown;

/**
 * Validates the `config` of an `app_control` policy rule exactly as the agent does (docs/strategy/APP_CONTROL_LOCKDOWN.md
 * section 3), so a rule the agent would refuse never reaches a device. On top of the agent's checks the server requires,
 * for `mode: enforce`, an approval that it recorded itself: a second person, a human, matching this exact content.
 *
 * Errors are `{path, code, message}`; `firstError()` returns a plain sentence for the legacy policy forms.
 */
class AppControlRuleValidator
{
    public const RULE_TYPE = 'app_control';

    public const MODES = ['audit', 'enforce'];
    public const SOURCES = ['template', 'custom'];
    public const TEMPLATES = ['allow_microsoft', 'default_windows'];
    public const DENY_GROUPS = ['dotnet_host', 'tamper_tools'];
    public const SINGLE_POLICY_FORMAT_ID = 'a244370e-44c9-4c06-b551-f6016e563076';
    public const MAX_HASHES = 2000;
    public const MAX_XML_BYTES = 2097152;

    /** Tools DMS itself runs; App Control is device-wide, so they can never be denied (agent: DmsRequiredTools). */
    public const DMS_REQUIRED_TOOLS = [
        'powershell.exe', 'pwsh.exe', 'cmd.exe', 'bcdedit.exe', 'diskpart.exe', 'mountvol.exe', 'vssadmin.exe', 'wbadmin.exe', 'reagentc.exe', 'reg.exe',
        'sc.exe', 'schtasks.exe', 'netsh.exe', 'dism.exe', 'icacls.exe', 'takeown.exe', 'w32tm.exe', 'net.exe', 'net1.exe', 'shutdown.exe',
        'msiexec.exe', 'wevtutil.exe', 'certutil.exe', 'robocopy.exe', 'manage-bde.exe', 'powercfg.exe', 'fsutil.exe', 'svchost.exe', 'rundll32.exe',
        'wmiprvse.exe', 'services.exe', 'lsass.exe', 'winlogon.exe', 'csrss.exe', 'smss.exe', 'wininit.exe', 'dmsfreeze.exe', 'dms.agent.service.exe',
        'citool.exe', 'wpr.exe', 'tzutil.exe',
    ];

    private const ALLOWED_KEYS = [
        'mode', 'revision', 'policy_name', 'policy_id', 'supplemental_policy_id', 'source', 'base_template', 'dms_paths',
        'include_default_deny', 'deny_file_names', 'deny_exclude', 'deny_groups', 'allow_paths', 'allow_hashes',
        'custom_xml_base64', 'custom_sha256', 'supplemental_xml_base64', 'min_audit_hours', 'advanced_boot_menu', 'approval',
    ];

    public function __construct(private readonly ?EnforceApprovalVerifier $verifier = null)
    {
    }

    /**
     * @return array{valid:bool,errors:list<array{path:string,code:string,message:string}>}
     */
    public function validate(mixed $config, bool $checkApproval = true): array
    {
        $errors = [];
        if (! is_array($config) || ($config !== [] && array_is_list($config))) {
            return ['valid' => false, 'errors' => [$this->error('config', 'invalid_type', 'App control config must be a JSON object.')]];
        }

        foreach (array_keys($config) as $key) {
            if (! in_array($key, self::ALLOWED_KEYS, true)) {
                $errors[] = $this->error((string) $key, 'unknown_key', sprintf('Unknown app_control setting "%s".', $key));
            }
        }

        $mode = $config['mode'] ?? 'audit';
        if (! is_string($mode) || ! in_array(strtolower($mode), self::MODES, true)) {
            $errors[] = $this->error('mode', 'invalid_value', 'mode must be "audit" or "enforce".');
            $mode = 'audit';
        }
        $mode = strtolower((string) $mode);

        $source = $config['source'] ?? 'template';
        if (! is_string($source) || ! in_array(strtolower($source), self::SOURCES, true)) {
            $errors[] = $this->error('source', 'invalid_value', 'source must be "template" or "custom".');
            $source = 'template';
        }
        $source = strtolower((string) $source);

        if (array_key_exists('base_template', $config) && (! is_string($config['base_template']) || ! in_array(strtolower($config['base_template']), self::TEMPLATES, true))) {
            $errors[] = $this->error('base_template', 'invalid_value', 'base_template must be allow_microsoft or default_windows.');
        }

        $policyId = $this->guid($config, 'policy_id', $errors);
        $suppId = $this->guid($config, 'supplemental_policy_id', $errors);
        foreach ([['policy_id', $policyId], ['supplemental_policy_id', $suppId]] as [$path, $value]) {
            if ($value === self::SINGLE_POLICY_FORMAT_ID) {
                $errors[] = $this->error($path, 'invalid_value', 'The single-policy-format id cannot be used; DMS uses the multiple-policy format.');
            }
        }
        if ($policyId !== null && $suppId !== null && $policyId === $suppId) {
            $errors[] = $this->error('supplemental_policy_id', 'invalid_value', 'policy_id and supplemental_policy_id must be different.');
        }

        if (array_key_exists('revision', $config) && (! is_int($config['revision']) || $config['revision'] < 1 || $config['revision'] > 65535)) {
            $errors[] = $this->error('revision', 'invalid_value', 'revision must be an integer from 1 to 65535.');
        }

        if (array_key_exists('min_audit_hours', $config) && ! is_int($config['min_audit_hours'])) {
            $errors[] = $this->error('min_audit_hours', 'invalid_type', 'min_audit_hours must be a whole number (1 to 720).');
        }

        if (array_key_exists('policy_name', $config) && (! is_string($config['policy_name']) || trim($config['policy_name']) === '' || mb_strlen($config['policy_name']) > 120)) {
            $errors[] = $this->error('policy_name', 'invalid_value', 'policy_name must be 1 to 120 characters.');
        }

        foreach (['include_default_deny', 'advanced_boot_menu'] as $flag) {
            if (array_key_exists($flag, $config) && ! is_bool($config[$flag])) {
                $errors[] = $this->error($flag, 'invalid_type', $flag.' must be true or false.');
            }
        }

        foreach (['dms_paths', 'allow_paths', 'deny_file_names', 'deny_exclude', 'deny_groups'] as $listKey) {
            if (array_key_exists($listKey, $config) && ! $this->isStringList($config[$listKey])) {
                $errors[] = $this->error($listKey, 'invalid_type', $listKey.' must be a list of text values.');
            }
        }

        if ($this->isStringList($config['deny_groups'] ?? [])) {
            foreach ($config['deny_groups'] ?? [] as $i => $group) {
                if (! in_array($group, self::DENY_GROUPS, true)) {
                    $errors[] = $this->error("deny_groups.$i", 'invalid_value', 'Unknown deny group "'.$this->clip($group).'". Allowed: '.implode(', ', self::DENY_GROUPS).'.');
                }
            }
        }

        if ($this->isStringList($config['deny_file_names'] ?? [])) {
            foreach ($config['deny_file_names'] ?? [] as $i => $name) {
                if (preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $name) !== 1) {
                    $errors[] = $this->error("deny_file_names.$i", 'invalid_value', 'deny_file_names entry "'.$this->clip($name).'" is not a plain file name.');
                } elseif (in_array(strtolower($name), self::DMS_REQUIRED_TOOLS, true)) {
                    $errors[] = $this->error("deny_file_names.$i", 'dms_required_tool', '"'.$name.'" is a tool DMS itself runs; App Control is device-wide, so it cannot be denied. Keep students away from it by not making them local administrators.');
                }
            }
        }

        foreach (['dms_paths', 'allow_paths'] as $pathKey) {
            if ($this->isStringList($config[$pathKey] ?? [])) {
                foreach ($config[$pathKey] ?? [] as $i => $path) {
                    $problem = self::pathProblem($path);
                    if ($problem !== null) {
                        $errors[] = $this->error("$pathKey.$i", 'invalid_path', 'Path "'.$this->clip($path).'": '.$problem);
                    }
                }
            }
        }

        if (array_key_exists('allow_hashes', $config)) {
            if (! is_array($config['allow_hashes']) || ($config['allow_hashes'] !== [] && ! array_is_list($config['allow_hashes']))) {
                $errors[] = $this->error('allow_hashes', 'invalid_type', 'allow_hashes must be a list.');
            } elseif (count($config['allow_hashes']) > self::MAX_HASHES) {
                $errors[] = $this->error('allow_hashes', 'too_many', 'At most '.self::MAX_HASHES.' allowed files by hash.');
            } else {
                foreach ($config['allow_hashes'] as $i => $row) {
                    $sha = is_array($row) ? ($row['sha256'] ?? null) : null;
                    if (! is_string($sha) || preg_match('/^[0-9a-fA-F]{64}$/', $sha) !== 1) {
                        $errors[] = $this->error("allow_hashes.$i.sha256", 'invalid_value', 'sha256 must be 64 hex characters (the Authenticode SHA-256 from the event, not the flat file hash).');
                    }
                    if (is_array($row) && array_key_exists('name', $row) && ! is_string($row['name'])) {
                        $errors[] = $this->error("allow_hashes.$i.name", 'invalid_type', 'name must be text.');
                    }
                }
            }
        }

        $this->customPolicy($config, $source, $errors);

        if (isset($config['supplemental_xml_base64'])) {
            $bytes = is_string($config['supplemental_xml_base64']) ? base64_decode($config['supplemental_xml_base64'], true) : false;
            if ($bytes === false || strlen($bytes) > self::MAX_XML_BYTES) {
                $errors[] = $this->error('supplemental_xml_base64', 'invalid_value', 'supplemental_xml_base64 is not valid base64 or is too large.');
            }
        }

        if ($mode === 'enforce' && $checkApproval && $errors === []) {
            $problem = ($this->verifier ?? app(EnforceApprovalVerifier::class))->problem($config);
            if ($problem !== null) {
                $errors[] = $this->error('approval', 'approval_required', $problem);
            }
        }

        return ['valid' => $errors === [], 'errors' => $errors];
    }

    public function firstError(mixed $config): ?string
    {
        $result = $this->validate($config);

        return $result['valid'] ? null : $result['errors'][0]['message'];
    }

    /**
     * Same path rules as the agent (AppControlPolicyBuilder.ValidatePath).
     */
    public static function pathProblem(string $path): ?string
    {
        if (strlen($path) > 260 || str_contains($path, '..') || preg_match('/["<>|\x00\/]/', $path) === 1) {
            return 'contains forbidden characters or is too long.';
        }
        if (preg_match('/^([A-Za-z]:\\\\|%OSDRIVE%\\\\)/', $path) !== 1) {
            return 'must be an absolute path (C:\\... or %OSDRIVE%\\...).';
        }

        $segments = array_values(array_filter(explode('\\', $path), fn (string $s) => $s !== ''));
        array_shift($segments);
        $last = count($segments) - 1;
        foreach ($segments as $i => $segment) {
            if ($i < $last && (str_contains($segment, '*') || str_contains($segment, '?'))) {
                return 'a wildcard is only allowed in the last segment.';
            }
        }
        $wild = $segments !== [] && (str_contains($segments[$last], '*') || str_contains($segments[$last], '?'));
        if ($wild && count($segments) < 3) {
            return 'a wildcard path must be at least two folders deep (for example C:\\Program Files\\Vendor\\*).';
        }
        $lower = strtolower($path);
        foreach (['\\users\\', '\\programdata\\', '\\windows\\temp', '\\temp\\', '\\appdata\\', '\\downloads\\'] as $bad) {
            if (str_contains($lower, $bad)) {
                return 'points into a user-writable location.';
            }
        }

        return null;
    }

    /**
     * @param  array<string,mixed>  $config
     * @param  list<array{path:string,code:string,message:string}>  $errors
     */
    private function customPolicy(array $config, string $source, array &$errors): void
    {
        $xml = $config['custom_xml_base64'] ?? null;
        $sha = $config['custom_sha256'] ?? null;
        if ($source !== 'custom') {
            return;
        }
        if (! is_string($xml) || $xml === '') {
            $errors[] = $this->error('custom_xml_base64', 'required', 'A custom policy needs custom_xml_base64 (a compiled binary is not accepted: it could not be deployed in audit mode first).');

            return;
        }
        $bytes = base64_decode($xml, true);
        if ($bytes === false) {
            $errors[] = $this->error('custom_xml_base64', 'invalid_value', 'custom_xml_base64 is not valid base64.');

            return;
        }
        if (strlen($bytes) > self::MAX_XML_BYTES) {
            $errors[] = $this->error('custom_xml_base64', 'too_large', 'The custom policy is larger than 2 MB.');
        }
        if (! is_string($sha) || preg_match('/^[0-9a-fA-F]{64}$/', $sha) !== 1) {
            $errors[] = $this->error('custom_sha256', 'required', 'custom_sha256 (SHA-256 of the decoded XML) is required.');
        } elseif (! hash_equals(strtolower($sha), hash('sha256', $bytes))) {
            $errors[] = $this->error('custom_sha256', 'mismatch', 'custom_sha256 does not match the custom policy.');
        }
    }

    /**
     * @param  array<string,mixed>  $config
     * @param  list<array{path:string,code:string,message:string}>  $errors
     */
    private function guid(array $config, string $key, array &$errors): ?string
    {
        if (! array_key_exists($key, $config)) {
            return null;
        }
        $value = $config[$key];
        $trimmed = is_string($value) ? strtolower(trim($value, " {}")) : '';
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $trimmed) !== 1) {
            $errors[] = $this->error($key, 'invalid_value', $key.' must be a GUID.');

            return null;
        }

        return $trimmed;
    }

    private function isStringList(mixed $value): bool
    {
        if (! is_array($value) || ($value !== [] && ! array_is_list($value))) {
            return false;
        }
        foreach ($value as $item) {
            if (! is_string($item)) {
                return false;
            }
        }

        return true;
    }

    private function clip(string $text): string
    {
        return mb_strlen($text) > 60 ? mb_substr($text, 0, 60).'...' : $text;
    }

    /**
     * @return array{path:string,code:string,message:string}
     */
    private function error(string $path, string $code, string $message): array
    {
        return ['path' => $path, 'code' => $code, 'message' => $message];
    }
}
