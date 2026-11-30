<?php

namespace App\Services\Protection;

use App\Support\Protection\ProtectionProviders;

/**
 * Validates the `config` of a `workstation_protection` policy rule (contract section 3) and the
 * identical object carried by `protection_configure` jobs.
 *
 * Validation is strict about types (no coercion) because the stored rule config is sent to agents as-is.
 * `normalize()` additionally returns a cleaned copy (trimmed strings, upper-case drive letters,
 * de-duplicated exclusions) for callers that want to store the canonical form.
 */
class WorkstationProtectionRuleValidator
{
    public const RULE_TYPE = 'workstation_protection';

    /** Ids a rule may name: see {@see ProtectionProviders::ruleIds()} (`recovery` is in the catalog but cannot be selected yet). */
    public const PROVIDERS = ProtectionProviders::RULE_IDS;
    public const OVERLAY_TYPES = ['ram', 'disk'];
    public const PRESETS = ['dms_agent_state', 'domain_trust', 'defender_definitions'];
    public const INITIAL_MODES = ['frozen', 'thawed', 'thawed_locked', 'audit_only'];

    private const ALLOWED_KEYS = [
        'provider', 'volumes', 'overlay', 'file_exclusions', 'registry_exclusions', 'exclusion_presets',
        'persistent_spaces', 'disable_fast_startup', 'initial_mode',
        'baseline', 'host_space', 'persistent_folders',
    ];

    /** Keys that only the `vhdx` provider understands. */
    private const VHDX_ONLY_KEYS = ['baseline', 'host_space', 'persistent_folders'];

    /** DMS Native Protection (`vhdx`) limits, draft contract v0 section 3. */
    public const VHDX_KEEP_VERSIONS_MIN = 1;
    public const VHDX_KEEP_VERSIONS_MAX = 5;
    public const VHDX_MAX_FOLDERS = 16;
    public const VHDX_HOST_SPACE_MIN_MB = 1024;
    public const VHDX_HOST_SPACE_MAX_MB = 4194304;

    /** Reserve file the engine keeps on the host volume and releases at the critical level (engine 0.5.1); 0 turns it off. */
    public const VHDX_RESERVE_MIN_MB = 256;
    public const VHDX_RESERVE_MAX_MB = 1048576;

    /** Native kernel driver limits (Phase 5/6): C: only with the system_volume capability (engine decides), RAM or disk overlay, one shared overlay budget. */
    public const NATIVE_MAX_VOLUMES = 16;
    public const NATIVE_VOLUME_OVERLAY_MIN_MB = 16;
    public const NATIVE_VOLUME_OVERLAY_MAX_MB = 16384;
    /** Phase 6: persistent spaces are fixed VHDX files, 64 MiB to 1 TiB, at most 8 per volume. */
    public const NATIVE_MAX_SPACES = 8;
    public const NATIVE_SPACE_MAX_MB = 1048576;

    private const MAX_EXCLUSIONS = 500;
    private const OVERLAY_MIN_MB = 128;
    private const OVERLAY_MAX_MB = 1048576;
    private const THRESHOLD_MIN_MB = 64;

    /**
     * @return array{valid:bool,errors:list<array{path:string,code:string,message:string}>,config:array<string,mixed>}
     */
    public function validate(mixed $config): array
    {
        $errors = [];
        $normalized = [];

        if (! is_array($config) || ($config !== [] && array_is_list($config))) {
            return [
                'valid' => false,
                'errors' => [['path' => 'config', 'code' => 'invalid_type', 'message' => 'Workstation protection config must be a JSON object.']],
                'config' => [],
            ];
        }

        foreach (array_keys($config) as $key) {
            if (! in_array($key, self::ALLOWED_KEYS, true)) {
                $errors[] = $this->error((string) $key, 'unknown_key', sprintf('Unknown workstation_protection setting "%s".', $key));
            }
        }

        if (array_key_exists('provider', $config)) {
            if ($config['provider'] === ProtectionProviders::RECOVERY) {
                $errors[] = $this->error('provider', 'provider_not_available', 'The DMS Recovery provider (experimental) is planned for later and cannot be used in a policy yet.');
            } elseif (! is_string($config['provider']) || ! in_array($config['provider'], self::PROVIDERS, true)) {
                $errors[] = $this->error('provider', 'invalid_value', 'provider must be one of: '.implode(', ', self::PROVIDERS).'.');
            } else {
                $normalized['provider'] = $config['provider'];
            }
        }

        if (array_key_exists('volumes', $config)) {
            $volumes = $this->volumes($config['volumes'], $errors);
            if ($volumes !== null) {
                $normalized['volumes'] = $volumes;
            }
        }

        if (array_key_exists('overlay', $config)) {
            $overlay = $this->overlay($config['overlay'], $errors);
            if ($overlay !== null) {
                $normalized['overlay'] = $overlay;
            }
        }

        if (array_key_exists('file_exclusions', $config)) {
            $list = $this->exclusions($config['file_exclusions'], 'file_exclusions', $errors, fn (string $v) => ExclusionPolicy::denyFileExclusion($v), fn (string $v) => ExclusionPolicy::canonicalFileKey($v));
            if ($list !== null) {
                $normalized['file_exclusions'] = $list;
            }
        }

        if (array_key_exists('registry_exclusions', $config)) {
            $list = $this->exclusions($config['registry_exclusions'], 'registry_exclusions', $errors, fn (string $v) => ExclusionPolicy::denyRegistryExclusion($v), fn (string $v) => ExclusionPolicy::canonicalRegistryKey($v));
            if ($list !== null) {
                $normalized['registry_exclusions'] = $list;
            }
        }

        if (array_key_exists('exclusion_presets', $config)) {
            $presets = $this->presets($config['exclusion_presets'], $errors);
            if ($presets !== null) {
                $normalized['exclusion_presets'] = $presets;
            }
        }

        if (array_key_exists('persistent_spaces', $config)) {
            $spaces = $this->persistentSpaces($config['persistent_spaces'], $errors, ($config['provider'] ?? null) === 'native');
            if ($spaces !== null) {
                $normalized['persistent_spaces'] = $spaces;
            }
        }

        if (array_key_exists('disable_fast_startup', $config)) {
            if (! is_bool($config['disable_fast_startup'])) {
                $errors[] = $this->error('disable_fast_startup', 'invalid_type', 'disable_fast_startup must be true or false.');
            } else {
                $normalized['disable_fast_startup'] = $config['disable_fast_startup'];
            }
        }

        if (array_key_exists('initial_mode', $config)) {
            if (! is_string($config['initial_mode']) || ! in_array($config['initial_mode'], self::INITIAL_MODES, true)) {
                $errors[] = $this->error('initial_mode', 'invalid_value', 'initial_mode must be one of: '.implode(', ', self::INITIAL_MODES).'.');
            } else {
                $normalized['initial_mode'] = $config['initial_mode'];
            }
        }

        if (($normalized['provider'] ?? null) === 'native') {
            $this->nativeRules($config, $normalized, $errors);
        }

        if (array_key_exists('baseline', $config)) {
            $baseline = $this->baseline($config['baseline'], $errors);
            if ($baseline !== null) {
                $normalized['baseline'] = $baseline;
            }
        }
        if (array_key_exists('host_space', $config)) {
            $hostSpace = $this->hostSpace($config['host_space'], $errors);
            if ($hostSpace !== null) {
                $normalized['host_space'] = $hostSpace;
            }
        }
        if (array_key_exists('persistent_folders', $config)) {
            $folders = $this->persistentFolders($config['persistent_folders'], $errors);
            if ($folders !== null) {
                $normalized['persistent_folders'] = $folders;
            }
        }

        if (($normalized['provider'] ?? null) === ProtectionProviders::VHDX) {
            $this->vhdxRules($config, $normalized, $errors);
        } else {
            foreach (self::VHDX_ONLY_KEYS as $key) {
                if (array_key_exists($key, $config)) {
                    $errors[] = $this->error($key, 'not_supported_by_provider', sprintf('%s is a setting of the DMS Native Protection provider (experimental); set "provider": "vhdx" to use it.', $key));
                }
            }
        }

        return ['valid' => $errors === [], 'errors' => $errors, 'config' => $errors === [] ? $normalized : []];
    }

    /**
     * Extra rules when the provider is `native` (the Phase 5 kernel driver). The engine refuses the same things with
     * `invalid_request` / `provider_unavailable`; refusing them here keeps the operator from queueing a job that can
     * only fail. Runs on the already type-checked values, so it adds errors only for well-formed input.
     *
     * @param  array<string,mixed>  $config
     * @param  array<string,mixed>  $normalized
     * @param  list<array{path:string,code:string,message:string}>  $errors
     */
    private function nativeRules(array $config, array $normalized, array &$errors): void
    {
        $protected = 0;
        if (! array_key_exists('volumes', $config)) {
            $errors[] = $this->error('volumes', 'volumes_required', 'The native driver needs an explicit list of volumes (for example D:, or C: when the driver supports the system volume).');
        } elseif (isset($normalized['volumes'])) {
            if (count($normalized['volumes']) > self::NATIVE_MAX_VOLUMES) {
                $errors[] = $this->error('volumes', 'too_many', sprintf('The native driver protects at most %d volumes.', self::NATIVE_MAX_VOLUMES));
            }
            foreach ($normalized['volumes'] as $index => $volume) {
                if ($volume['protect']) {
                    $protected++;
                }
            }
        }

        $overlay = $normalized['overlay'] ?? null;
        if (is_array($overlay) && isset($overlay['max_size_mb']) && $protected > 0) {
            $each = intdiv((int) $overlay['max_size_mb'], $protected);
            if ($each < self::NATIVE_VOLUME_OVERLAY_MIN_MB || $each > self::NATIVE_VOLUME_OVERLAY_MAX_MB) {
                $errors[] = $this->error('overlay.max_size_mb', 'out_of_range', sprintf(
                    'The overlay budget is split evenly across %d protected volume(s): each gets %d MiB, but the driver needs %d to %d MiB per volume.',
                    $protected,
                    $each,
                    self::NATIVE_VOLUME_OVERLAY_MIN_MB,
                    self::NATIVE_VOLUME_OVERLAY_MAX_MB
                ));
            }
        }

        foreach (['file_exclusions' => 'File exclusions', 'registry_exclusions' => 'Registry exclusions', 'exclusion_presets' => 'Exclusion presets'] as $key => $label) {
            if (! empty($config[$key])) {
                $errors[] = $this->error($key, 'not_supported_by_provider', $label.' are not supported by the native driver (no file or registry exclusions; use a persistent space instead). Remove them or use the UWF provider.');
            }
        }

        $spaces = $normalized['persistent_spaces'] ?? [];
        if (count($spaces) > self::NATIVE_MAX_SPACES) {
            $errors[] = $this->error('persistent_spaces', 'too_many', sprintf('The native driver supports at most %d persistent spaces per volume.', self::NATIVE_MAX_SPACES));
        }
        foreach ($spaces as $index => $space) {
            if ($space['size_mb'] > self::NATIVE_SPACE_MAX_MB) {
                $errors[] = $this->error("persistent_spaces.$index.size_mb", 'out_of_range', sprintf('size_mb must be between 64 and %d for the native driver.', self::NATIVE_SPACE_MAX_MB));
            }
        }
    }

    /**
     * Extra rules when the provider is `vhdx` (DMS Native Protection, experimental; draft contract v0 section 3): the system volume
     * C: only, no overlay, no exclusions, no persistent spaces (persistent folders replace them). Runs on type-checked values.
     *
     * @param  array<string,mixed>  $config
     * @param  array<string,mixed>  $normalized
     * @param  list<array{path:string,code:string,message:string}>  $errors
     */
    private function vhdxRules(array $config, array $normalized, array &$errors): void
    {
        $name = 'The DMS Native Protection provider (experimental)';

        foreach ($normalized['volumes'] ?? [] as $index => $volume) {
            if ($volume['volume'] !== 'C:') {
                $errors[] = $this->error("volumes.$index.volume", 'not_supported_by_provider', $name.' protects the system volume C: only in this version; data volumes come later. Remove '.$volume['volume'].' or use another provider.');
            }
        }
        if (count($normalized['volumes'] ?? []) > 1) {
            $errors[] = $this->error('volumes', 'too_many', $name.' protects one volume (C:) in this version.');
        }

        if (! empty($config['overlay'])) {
            $errors[] = $this->error('overlay', 'not_supported_by_provider', $name.' has no overlay setting: changes go to a differencing disk on the host volume and its free space is watched with host_space instead. Remove overlay.');
        }
        foreach (['file_exclusions' => 'File exclusions', 'registry_exclusions' => 'Registry exclusions', 'exclusion_presets' => 'Exclusion presets'] as $key => $label) {
            if (! empty($config[$key])) {
                $errors[] = $this->error($key, 'not_supported_by_provider', $label.' are not supported by '.lcfirst($name).': the whole system volume returns to its baseline at every restart. Use persistent_folders for data that must survive, or another provider.');
            }
        }
        if (! empty($config['persistent_spaces'])) {
            $errors[] = $this->error('persistent_spaces', 'not_supported_by_provider', 'Persistent spaces are not supported by '.lcfirst($name).'; use persistent_folders (folders redirected outside the protected disk) instead.');
        }
    }

    /**
     * @param  list<array{path:string,code:string,message:string}>  $errors
     * @return array{keep_versions?:int}|null
     */
    private function baseline(mixed $value, array &$errors): ?array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $errors[] = $this->error('baseline', 'invalid_type', 'baseline must be an object such as {"keep_versions": 2}.');

            return null;
        }
        $unknown = array_diff(array_keys($value), ['keep_versions']);
        if ($unknown !== []) {
            $errors[] = $this->error('baseline', 'unknown_key', 'Unknown baseline setting "'.implode('", "', $unknown).'".');

            return null;
        }
        $out = [];
        if (array_key_exists('keep_versions', $value)) {
            if (! is_int($value['keep_versions']) || $value['keep_versions'] < self::VHDX_KEEP_VERSIONS_MIN || $value['keep_versions'] > self::VHDX_KEEP_VERSIONS_MAX) {
                $errors[] = $this->error('baseline.keep_versions', 'out_of_range', sprintf('baseline.keep_versions must be an integer between %d and %d (older baseline versions are deleted to save host space).', self::VHDX_KEEP_VERSIONS_MIN, self::VHDX_KEEP_VERSIONS_MAX));

                return null;
            }
            $out['keep_versions'] = $value['keep_versions'];
        }

        return $out;
    }

    /**
     * @param  list<array{path:string,code:string,message:string}>  $errors
     * @return array{warning_free_mb?:int,critical_free_mb?:int,reserve_mb?:int}|null
     */
    private function hostSpace(mixed $value, array &$errors): ?array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $errors[] = $this->error('host_space', 'invalid_type', 'host_space must be an object such as {"warning_free_mb": 20480, "critical_free_mb": 10240}.');

            return null;
        }
        $unknown = array_diff(array_keys($value), ['warning_free_mb', 'critical_free_mb', 'reserve_mb']);
        if ($unknown !== []) {
            $errors[] = $this->error('host_space', 'unknown_key', 'Unknown host_space setting "'.implode('", "', $unknown).'".');

            return null;
        }
        $out = [];
        $ok = true;
        foreach (['warning_free_mb', 'critical_free_mb'] as $key) {
            if (! array_key_exists($key, $value)) {
                continue;
            }
            if (! is_int($value[$key]) || $value[$key] < self::VHDX_HOST_SPACE_MIN_MB || $value[$key] > self::VHDX_HOST_SPACE_MAX_MB) {
                $errors[] = $this->error("host_space.$key", 'out_of_range', sprintf('host_space.%s must be an integer number of MB between %d and %d (free space left on the host volume).', $key, self::VHDX_HOST_SPACE_MIN_MB, self::VHDX_HOST_SPACE_MAX_MB));
                $ok = false;
                continue;
            }
            $out[$key] = $value[$key];
        }
        if (array_key_exists('reserve_mb', $value)) {
            $reserve = $value['reserve_mb'];
            if (! is_int($reserve) || ($reserve !== 0 && ($reserve < self::VHDX_RESERVE_MIN_MB || $reserve > self::VHDX_RESERVE_MAX_MB))) {
                $errors[] = $this->error('host_space.reserve_mb', 'out_of_range', sprintf('host_space.reserve_mb must be 0 (off) or an integer number of MB between %d and %d (space the engine holds back and releases when the host volume is critically low).', self::VHDX_RESERVE_MIN_MB, self::VHDX_RESERVE_MAX_MB));
                $ok = false;
            } else {
                $out['reserve_mb'] = $reserve;
            }
        }
        if ($ok && isset($out['warning_free_mb'], $out['critical_free_mb']) && $out['critical_free_mb'] >= $out['warning_free_mb']) {
            $errors[] = $this->error('host_space.critical_free_mb', 'invalid_order', 'critical_free_mb must be lower than warning_free_mb (the critical level is reached when less space is left).');
            $ok = false;
        }

        return $ok ? $out : null;
    }

    /**
     * Folders redirected outside the protected disk so their content survives restores. Safe-path rules: an absolute path on C: inside a
     * user-data location (C:\Users\<user>\<folder> or C:\ProgramData\<folder>); never a volume root, a profile root, Windows, Program Files,
     * the DMS directories, relative or traversal paths, UNC paths or wildcards.
     *
     * @param  list<array{path:string,code:string,message:string}>  $errors
     * @return list<array{path:string,label?:string}>|null
     */
    private function persistentFolders(mixed $value, array &$errors): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $errors[] = $this->error('persistent_folders', 'invalid_type', 'persistent_folders must be a list of {"path":"C:\\Users\\Public\\Persistent","label":"Persistent"}.');

            return null;
        }
        if (count($value) > self::VHDX_MAX_FOLDERS) {
            $errors[] = $this->error('persistent_folders', 'too_many', sprintf('At most %d persistent folders are supported.', self::VHDX_MAX_FOLDERS));

            return null;
        }

        $folders = [];
        $seenPaths = [];
        $seenLabels = [];
        $valid = true;
        foreach ($value as $index => $entry) {
            $at = "persistent_folders.$index";
            if (! is_array($entry) || ($entry !== [] && array_is_list($entry))) {
                $errors[] = $this->error($at, 'invalid_type', 'Each persistent folder must be an object.');
                $valid = false;
                continue;
            }
            $unknown = array_diff(array_keys($entry), ['path', 'label']);
            if ($unknown !== []) {
                $errors[] = $this->error($at, 'unknown_key', 'Unknown persistent folder setting "'.implode('", "', $unknown).'".');
                $valid = false;
                continue;
            }

            $reason = null;
            $path = is_string($entry['path'] ?? null) ? $this->safeFolderPath($entry['path'], $reason) : null;
            if ($path === null) {
                $errors[] = $this->error("$at.path", is_string($entry['path'] ?? null) ? 'unsafe_path' : 'invalid_type', $reason ?? 'path must be a string such as "C:\\Users\\Public\\Persistent".');
                $valid = false;
                continue;
            }
            if (isset($seenPaths[strtolower($path)])) {
                $errors[] = $this->error("$at.path", 'duplicate', "The folder $path is listed more than once.");
                $valid = false;
                continue;
            }
            $seenPaths[strtolower($path)] = true;

            $folder = ['path' => $path];
            if (array_key_exists('label', $entry)) {
                $label = $entry['label'];
                if (! is_string($label) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,31}$/', $label) !== 1) {
                    $errors[] = $this->error("$at.label", 'invalid_value', 'label must be 1 to 32 letters, digits, "_" or "-" (it names the redirected folder on the host volume).');
                    $valid = false;
                    continue;
                }
                if (isset($seenLabels[strtolower($label)])) {
                    $errors[] = $this->error("$at.label", 'duplicate', "The label $label is used more than once.");
                    $valid = false;
                    continue;
                }
                $seenLabels[strtolower($label)] = true;
                $folder['label'] = $label;
            }
            $folders[] = $folder;
        }

        return $valid ? $folders : null;
    }

    /**
     * Canonical (backslashes, no trailing separator) form of a safe persistent folder path, or null with the reason.
     */
    private function safeFolderPath(string $raw, ?string &$reason): ?string
    {
        $path = rtrim(str_replace('/', '\\', trim($raw)), '\\');
        $hint = ' Use a folder such as C:\\Users\\Public\\Persistent.';

        if ($path === '' || strlen($path) > 240) {
            $reason = 'path must be 1 to 240 characters.'.$hint;

            return null;
        }
        if (preg_match('/^[A-Za-z]:\\\\[^\\\\]/', $path) !== 1) {
            $reason = 'path must be an absolute path on the system volume C: (no relative, UNC or device paths, and not a volume root).'.$hint;

            return null;
        }
        if (strtoupper($path[0]) !== 'C') {
            $reason = 'path must be on C:, the host volume this provider protects.'.$hint;

            return null;
        }
        if (preg_match('/[<>"|?*\x00-\x1f]/', $path) === 1 || strpos($path, ':', 2) !== false) {
            $reason = 'path contains characters that are not allowed (wildcards, quotes, pipes, control characters or stream names).'.$hint;

            return null;
        }
        $segments = explode('\\', substr($path, 3));
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || rtrim($segment, ' .') !== $segment) {
                $reason = 'path must not contain empty, "." or ".." segments, or segments that end in a space or a dot.'.$hint;

                return null;
            }
        }

        $canonical = 'C:\\'.implode('\\', $segments);
        $lower = strtolower($canonical);
        $denied = ['c:\\windows', 'c:\\program files', 'c:\\program files (x86)', 'c:\\dmsnative', 'c:\\programdata\\dms', 'c:\\programdata\\microsoft', 'c:\\system volume information', 'c:\\$recycle.bin', 'c:\\recovery', 'c:\\boot'];
        foreach ($denied as $prefix) {
            if ($lower === $prefix || str_starts_with($lower, $prefix.'\\')) {
                $reason = 'path must not be inside Windows, Program Files, the DMS directories or other system locations.'.$hint;

                return null;
            }
        }

        $first = strtolower($segments[0]);
        if ($first === 'users') {
            if (count($segments) < 3) {
                $reason = 'path must be a folder inside a user profile (C:\\Users\\<user>\\<folder>), not the Users folder or a whole profile.'.$hint;

                return null;
            }

            return $canonical;
        }
        if ($first === 'programdata' && count($segments) >= 2) {
            return $canonical;
        }

        $reason = 'path must be under a user-data location: C:\\Users\\<user>\\<folder> or C:\\ProgramData\\<folder>.'.$hint;

        return null;
    }

    /**
     * First error message, for callers that report a single string (the existing policy forms).
     */
    public function firstError(mixed $config): ?string
    {
        $result = $this->validate($config);
        if ($result['valid']) {
            return null;
        }

        $first = $result['errors'][0];

        return sprintf('workstation_protection: %s (%s)', $first['message'], $first['path']);
    }

    /**
     * @param  list<array{path:string,code:string,message:string}>  $errors
     * @return list<array{volume:string,protect:bool}>|null
     */
    private function volumes(mixed $value, array &$errors): ?array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === []) {
            $errors[] = $this->error('volumes', 'invalid_type', 'volumes must be a non-empty list of {"volume":"C:","protect":true}.');

            return null;
        }

        $volumes = [];
        $seen = [];
        $valid = true;
        foreach ($value as $index => $entry) {
            $path = "volumes.$index";
            if (! is_array($entry) || ($entry !== [] && array_is_list($entry))) {
                $errors[] = $this->error($path, 'invalid_type', 'Each volume must be an object.');
                $valid = false;
                continue;
            }

            $unknown = array_diff(array_keys($entry), ['volume', 'protect']);
            if ($unknown !== []) {
                $errors[] = $this->error($path, 'unknown_key', 'Unknown volume setting "'.implode('", "', $unknown).'".');
                $valid = false;
                continue;
            }

            $letter = $entry['volume'] ?? null;
            if (! is_string($letter) || preg_match('/^[A-Za-z]:$/', trim($letter)) !== 1) {
                $errors[] = $this->error("$path.volume", 'invalid_value', 'volume must be a drive letter such as "C:".');
                $valid = false;
                continue;
            }
            $letter = strtoupper(trim($letter));
            if (isset($seen[$letter])) {
                $errors[] = $this->error("$path.volume", 'duplicate', "Volume $letter is listed more than once.");
                $valid = false;
                continue;
            }
            $seen[$letter] = true;

            $protect = $entry['protect'] ?? true;
            if (! is_bool($protect)) {
                $errors[] = $this->error("$path.protect", 'invalid_type', 'protect must be true or false.');
                $valid = false;
                continue;
            }

            $volumes[] = ['volume' => $letter, 'protect' => $protect];
        }

        return $valid ? $volumes : null;
    }

    /**
     * @param  list<array{path:string,code:string,message:string}>  $errors
     * @return array<string,mixed>|null
     */
    private function overlay(mixed $value, array &$errors): ?array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $errors[] = $this->error('overlay', 'invalid_type', 'overlay must be an object.');

            return null;
        }

        $unknown = array_diff(array_keys($value), ['type', 'max_size_mb', 'warning_threshold_mb', 'critical_threshold_mb']);
        if ($unknown !== []) {
            $errors[] = $this->error('overlay', 'unknown_key', 'Unknown overlay setting "'.implode('", "', $unknown).'".');

            return null;
        }

        $overlay = [];
        $ok = true;

        if (array_key_exists('type', $value)) {
            if (! is_string($value['type']) || ! in_array($value['type'], self::OVERLAY_TYPES, true)) {
                $errors[] = $this->error('overlay.type', 'invalid_value', 'overlay.type must be "ram" or "disk".');
                $ok = false;
            } else {
                $overlay['type'] = $value['type'];
            }
        }

        $max = null;
        if (array_key_exists('max_size_mb', $value)) {
            if (! is_int($value['max_size_mb']) || $value['max_size_mb'] < self::OVERLAY_MIN_MB || $value['max_size_mb'] > self::OVERLAY_MAX_MB) {
                $errors[] = $this->error('overlay.max_size_mb', 'out_of_range', sprintf('overlay.max_size_mb must be an integer between %d and %d.', self::OVERLAY_MIN_MB, self::OVERLAY_MAX_MB));
                $ok = false;
            } else {
                $max = $overlay['max_size_mb'] = $value['max_size_mb'];
            }
        }

        $warning = $critical = null;
        foreach (['warning_threshold_mb', 'critical_threshold_mb'] as $key) {
            if (! array_key_exists($key, $value)) {
                continue;
            }
            if (! is_int($value[$key]) || $value[$key] < self::THRESHOLD_MIN_MB || $value[$key] > self::OVERLAY_MAX_MB) {
                $errors[] = $this->error("overlay.$key", 'out_of_range', sprintf('overlay.%s must be an integer between %d and %d.', $key, self::THRESHOLD_MIN_MB, self::OVERLAY_MAX_MB));
                $ok = false;
                continue;
            }
            $overlay[$key] = $value[$key];
            if ($key === 'warning_threshold_mb') {
                $warning = $value[$key];
            } else {
                $critical = $value[$key];
            }
        }

        if ($ok && $warning !== null && $critical !== null && $warning >= $critical) {
            $errors[] = $this->error('overlay.warning_threshold_mb', 'invalid_order', 'warning_threshold_mb must be lower than critical_threshold_mb.');
            $ok = false;
        }
        if ($ok && $max !== null) {
            foreach (['warning_threshold_mb' => $warning, 'critical_threshold_mb' => $critical] as $key => $threshold) {
                if ($threshold !== null && $threshold > $max) {
                    $errors[] = $this->error("overlay.$key", 'invalid_order', "$key cannot exceed max_size_mb.");
                    $ok = false;
                }
            }
        }

        return $ok ? $overlay : null;
    }

    /**
     * @param  list<array{path:string,code:string,message:string}>  $errors
     * @param  callable(string):?string  $deny
     * @param  callable(string):string  $canonical
     * @return list<string>|null
     */
    private function exclusions(mixed $value, string $field, array &$errors, callable $deny, callable $canonical): ?array
    {
        if (! is_array($value) || ($value !== [] && ! array_is_list($value))) {
            $errors[] = $this->error($field, 'invalid_type', "$field must be a list of strings.");

            return null;
        }
        if (count($value) > self::MAX_EXCLUSIONS) {
            $errors[] = $this->error($field, 'too_many', sprintf('%s may contain at most %d entries.', $field, self::MAX_EXCLUSIONS));

            return null;
        }

        $clean = [];
        $seen = [];
        $ok = true;
        foreach ($value as $index => $entry) {
            if (! is_string($entry) || trim($entry) === '' || strlen($entry) > 1024) {
                $errors[] = $this->error("$field.$index", 'invalid_value', 'Each exclusion must be a non-empty string of at most 1024 characters.');
                $ok = false;
                continue;
            }

            $denied = $deny($entry);
            if ($denied !== null) {
                // `exclusion_denied` is the same code the engine returns for the same condition (contract section 6).
                $errors[] = $this->error("$field.$index", 'exclusion_denied', $denied);
                $ok = false;
                continue;
            }

            $key = $canonical($entry);
            if (isset($seen[$key])) {
                continue; // silently de-duplicate
            }
            $seen[$key] = true;
            $clean[] = trim($entry);
        }

        return $ok ? $clean : null;
    }

    /**
     * @param  list<array{path:string,code:string,message:string}>  $errors
     * @return list<string>|null
     */
    private function presets(mixed $value, array &$errors): ?array
    {
        if (! is_array($value) || ($value !== [] && ! array_is_list($value))) {
            $errors[] = $this->error('exclusion_presets', 'invalid_type', 'exclusion_presets must be a list of preset names.');

            return null;
        }

        $presets = [];
        $ok = true;
        foreach ($value as $index => $preset) {
            if (! is_string($preset) || ! in_array($preset, self::PRESETS, true)) {
                $errors[] = $this->error("exclusion_presets.$index", 'invalid_value', 'Unknown exclusion preset; allowed: '.implode(', ', self::PRESETS).'.');
                $ok = false;
                continue;
            }
            $presets[$preset] = $preset;
        }

        return $ok ? array_values($presets) : null;
    }

    /**
     * @param  list<array{path:string,code:string,message:string}>  $errors
     * @return list<array<string,mixed>>|null
     */
    private function persistentSpaces(mixed $value, array &$errors, bool $native = false): ?array
    {
        if (! is_array($value) || ($value !== [] && ! array_is_list($value))) {
            $errors[] = $this->error('persistent_spaces', 'invalid_type', 'persistent_spaces must be a list of objects.');

            return null;
        }
        if (count($value) > 64) {
            $errors[] = $this->error('persistent_spaces', 'too_many', 'persistent_spaces may contain at most 64 entries.');

            return null;
        }

        $spaces = [];
        $ids = [];
        $letters = [];
        $ok = true;
        foreach ($value as $index => $space) {
            $path = "persistent_spaces.$index";
            if (! is_array($space) || ($space !== [] && array_is_list($space))) {
                $errors[] = $this->error($path, 'invalid_type', 'Each persistent space must be an object.');
                $ok = false;
                continue;
            }

            $unknown = array_diff(array_keys($space), ['id', 'label', 'drive_letter', 'size_mb', 'hidden']);
            if ($unknown !== []) {
                $errors[] = $this->error($path, 'unknown_key', 'Unknown persistent space setting "'.implode('", "', $unknown).'".');
                $ok = false;
                continue;
            }

            $entry = [];

            if (array_key_exists('id', $space)) {
                if (! is_string($space['id']) || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $space['id']) !== 1) {
                    $errors[] = $this->error("$path.id", 'invalid_value', 'id may contain letters, digits, "_" and "-" (max 64).');
                    $ok = false;
                    continue;
                }
                if (isset($ids[$space['id']])) {
                    $errors[] = $this->error("$path.id", 'duplicate', 'Duplicate persistent space id.');
                    $ok = false;
                    continue;
                }
                $ids[$space['id']] = true;
                $entry['id'] = $space['id'];
            }

            $label = $space['label'] ?? null;
            if (! is_string($label) || trim($label) === '' || mb_strlen($label) > 64) {
                $errors[] = $this->error("$path.label", 'invalid_value', 'label is required (1-64 characters).');
                $ok = false;
                continue;
            }
            $entry['label'] = trim($label);

            if (array_key_exists('drive_letter', $space)) {
                $letter = $space['drive_letter'];
                if ($native && $letter === null) {
                    // Native (Phase 6): a hidden space has no drive letter.
                    $entry['drive_letter'] = null;
                } elseif (! is_string($letter) || preg_match('/^[A-Za-z]:?$/', $letter) !== 1) {
                    $errors[] = $this->error("$path.drive_letter", 'invalid_value', 'drive_letter must be a single letter such as "P" or "P:".');
                    $ok = false;
                    continue;
                }
                if (is_string($letter)) {
                    $letter = strtoupper(substr($letter, 0, 1)).':';
                    if ($letter === 'C:' || isset($letters[$letter])) {
                        $errors[] = $this->error("$path.drive_letter", $letter === 'C:' ? 'invalid_value' : 'duplicate', $letter === 'C:' ? 'C: cannot be used for a persistent space.' : "Drive letter $letter is used more than once.");
                        $ok = false;
                        continue;
                    }
                    $letters[$letter] = true;
                    $entry['drive_letter'] = $letter;
                }
            }

            $size = $space['size_mb'] ?? null;
            if (! is_int($size) || $size < 64 || $size > 4194304) {
                $errors[] = $this->error("$path.size_mb", 'out_of_range', 'size_mb must be an integer between 64 and 4194304.');
                $ok = false;
                continue;
            }
            $entry['size_mb'] = $size;

            if (array_key_exists('hidden', $space)) {
                if (! is_bool($space['hidden'])) {
                    $errors[] = $this->error("$path.hidden", 'invalid_type', 'hidden must be true or false.');
                    $ok = false;
                    continue;
                }
                $entry['hidden'] = $space['hidden'];
            }

            $spaces[] = $entry;
        }

        return $ok ? $spaces : null;
    }

    /**
     * @return array{path:string,code:string,message:string}
     */
    private function error(string $path, string $code, string $message): array
    {
        return ['path' => $path, 'code' => $code, 'message' => $message];
    }
}
