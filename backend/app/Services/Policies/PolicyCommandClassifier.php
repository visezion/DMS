<?php

namespace App\Services\Policies;

/**
 * Decides whether policy rules can run a free-form command as SYSTEM on a device.
 *
 *  - standard   no rule carries command text (registry, firewall, DNS, ...): ordinary policy administrators manage these.
 *  - vetted     every command text is exactly one DMS ships in the built-in catalog (compared by SHA-256 of the normalized text).
 *  - privileged at least one command text is not shipped text (typed by a person, edited preset, custom preset): needs the
 *               policies.privileged_execute permission to write and a password-confirmed approval before it is sent to a device.
 *
 * Command text is found wherever a rule can hold it: `command` and `scheduled_task` rules, `reboot_command` of UWF and
 * reboot_restore_mode rules, script and process steps of reboot_restore_mode, and anything nested in baseline profiles.
 * An unknown rule type is scanned the same way, so a new rule type cannot hide a command from the classifier.
 */
class PolicyCommandClassifier
{
    public const STANDARD = 'standard';
    public const VETTED = 'vetted';
    public const PRIVILEGED = 'privileged';

    /** Longest command text accepted anywhere (the web forms already allowed 15000). */
    public const MAX_COMMAND_LENGTH = 15000;

    public const MIN_TIMEOUT_SECONDS = 30;
    public const MAX_TIMEOUT_SECONDS = 3600;

    /** Config keys that hold text a shell or interpreter will run. */
    private const COMMAND_KEYS = ['command', 'script', 'reboot_command', 'run_command', 'cmdline', 'shell_command'];

    /** @var array<string,true>|null */
    private static ?array $vettedHashes = null;

    /**
     * Every command text of one rule.
     *
     * @param  array<string,mixed>  $config
     * @return array<int,array{field:string,text:string}>
     */
    public function commandTexts(string $ruleType, array $config): array
    {
        $found = [];
        $this->walk($config, 'config', $found);

        return $found;
    }

    /**
     * @param  mixed  $node
     * @param  array<int,array{field:string,text:string}>  $found
     */
    private function walk(mixed $node, string $path, array &$found): void
    {
        if (! is_array($node)) {
            return;
        }
        $stepType = strtolower(trim((string) ($node['type'] ?? '')));
        $isStep = in_array($stepType, ['process', 'command'], true) || ($stepType === '' && str_contains($path, 'steps'));
        if ($isStep && is_string($node['path'] ?? null) && trim($node['path']) !== '' && ! array_key_exists('config', $node)) {
            $args = $node['args'] ?? $node['arguments'] ?? '';
            $args = is_array($args) ? implode(' ', array_map(fn ($a) => is_scalar($a) ? (string) $a : '', $args)) : (is_scalar($args) ? (string) $args : '');
            $found[] = ['field' => $path.'.path', 'text' => trim($node['path'].' '.$args)];
        }
        foreach ($node as $key => $value) {
            $childPath = $path.'.'.$key;
            if (is_string($key) && in_array(strtolower($key), self::COMMAND_KEYS, true) && is_string($value) && trim($value) !== '') {
                $found[] = ['field' => $childPath, 'text' => $value];
            } elseif (is_array($value)) {
                $this->walk($value, $childPath, $found);
            }
        }
    }

    /** The text a hash is made of: line endings unified, trailing spaces per line and the ends trimmed. Nothing else is normalized, so any edit changes the hash. */
    public static function normalize(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = array_map(fn (string $line) => rtrim($line), explode("\n", $text));

        return trim(implode("\n", $lines));
    }

    public static function hashText(string $text): string
    {
        return hash('sha256', self::normalize($text));
    }

    public function isVettedText(string $text): bool
    {
        return isset($this->vettedHashes()[self::hashText($text)]);
    }

    /**
     * SHA-256 of every command text DMS ships (apply rules, removal rules and the removal rules DMS derives), keyed by hash.
     * Built from the shipped defaults only: an override or custom preset stored in the settings is never vetted by being in the catalog.
     *
     * @return array<string,true>
     */
    public function vettedHashes(): array
    {
        if (self::$vettedHashes !== null) {
            return self::$vettedHashes;
        }
        $builder = app(PolicyRemovalRuleBuilder::class);
        $rules = [];
        foreach (app(PolicyCatalogService::class)->shippedDefaults() as $item) {
            $type = (string) ($item['rule_type'] ?? '');
            $config = is_array($item['rule_json'] ?? null) ? $item['rule_json'] : [];
            $rules[] = ['type' => $type, 'config' => $config];
            foreach (is_array($item['remove_rules'] ?? null) ? $item['remove_rules'] : [] as $rule) {
                if (is_array($rule)) {
                    $rules[] = ['type' => (string) ($rule['type'] ?? ''), 'config' => is_array($rule['config'] ?? null) ? $rule['config'] : []];
                }
            }
            foreach ($builder->buildRemovalRulesForPolicyRule($type, $config) as $rule) {
                $rules[] = ['type' => (string) ($rule['type'] ?? ''), 'config' => is_array($rule['config'] ?? null) ? $rule['config'] : []];
            }
        }
        $rules[] = $builder->buildUwfRemovalCommandRule();

        $hashes = [];
        foreach ($rules as $rule) {
            foreach ($this->commandTexts($rule['type'], $rule['config']) as $entry) {
                $hashes[self::hashText($entry['text'])] = true;
            }
        }

        return self::$vettedHashes = $hashes;
    }

    /** For tests: forget the cached hashes (the shipped catalog is read once per process). */
    public static function flushCache(): void
    {
        self::$vettedHashes = null;
    }

    /**
     * @param  array<int,array{type?:mixed,config?:mixed,enforce?:mixed}>  $rules  apply rules and removal rules, as stored
     * @return array{class:string,commands:array<int,array{rule:int,type:string,field:string,text:string,vetted:bool}>}
     */
    public function classifyRules(array $rules): array
    {
        $commands = [];
        $privileged = false;
        foreach (array_values($rules) as $index => $rule) {
            if (! is_array($rule)) {
                continue;
            }
            $type = strtolower(trim((string) ($rule['type'] ?? '')));
            $config = is_array($rule['config'] ?? null) ? $rule['config'] : [];
            foreach ($this->commandTexts($type, $config) as $entry) {
                $vetted = $this->isVettedText($entry['text']);
                $privileged = $privileged || ! $vetted;
                $commands[] = ['rule' => $index, 'type' => $type, 'field' => $entry['field'], 'text' => $entry['text'], 'vetted' => $vetted];
            }
        }

        return [
            'class' => $privileged ? self::PRIVILEGED : ($commands !== [] ? self::VETTED : self::STANDARD),
            'commands' => $commands,
        ];
    }

    /**
     * Hash of exactly what a device would run: apply rules in order, then the removal rules as a sorted set.
     * An approval is bound to this value; any change to a rule, a command or a removal rule changes it.
     *
     * @param  array<int,array<string,mixed>>  $rules
     * @param  array<int,array<string,mixed>>  $removalRules
     */
    public function contentHash(array $rules, array $removalRules): string
    {
        $apply = array_map(fn ($rule) => $this->canonicalRule($rule), array_values(array_filter($rules, 'is_array')));
        $removal = array_map(fn ($rule) => json_encode($this->canonicalRule($rule), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), array_values(array_filter($removalRules, 'is_array')));
        $removal = array_values(array_unique($removal));
        sort($removal, SORT_STRING);

        return hash('sha256', json_encode(['apply' => $apply, 'removal' => $removal], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** @param array<string,mixed> $rule */
    private function canonicalRule(array $rule): array
    {
        $config = is_array($rule['config'] ?? null) ? $rule['config'] : [];

        return [
            'type' => strtolower(trim((string) ($rule['type'] ?? ''))),
            'config' => $this->sortKeys($config),
            'enforce' => (bool) ($rule['enforce'] ?? true),
        ];
    }

    private function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $isList = array_is_list($value);
        $out = array_map(fn ($item) => $this->sortKeys($item), $value);
        if (! $isList) {
            ksort($out, SORT_STRING);
        }

        return $out;
    }

    /**
     * Safe parameters for command text: length, no NUL or control characters (tab and line breaks are fine), and a timeout in range.
     * Returns the first problem or null.
     *
     * @param  array<int,array<string,mixed>>  $rules
     */
    public function parameterError(array $rules): ?string
    {
        foreach (array_values($rules) as $index => $rule) {
            if (! is_array($rule)) {
                continue;
            }
            $type = strtolower(trim((string) ($rule['type'] ?? '')));
            $config = is_array($rule['config'] ?? null) ? $rule['config'] : [];
            foreach ($this->commandTexts($type, $config) as $entry) {
                if (mb_strlen($entry['text']) > self::MAX_COMMAND_LENGTH) {
                    return sprintf('A command is longer than %d characters (rule %d). Put long scripts in a file on the device.', self::MAX_COMMAND_LENGTH, $index + 1);
                }
                if (str_contains($entry['text'], PolicyCommandRedactor::MASK)) {
                    return sprintf('A command contains the mask "%s" that the dashboard shows instead of a secret (rule %d). Enter the real value.', PolicyCommandRedactor::MASK, $index + 1);
                }
                if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $entry['text']) === 1) {
                    return sprintf('A command contains a NUL or control character (rule %d). Remove it; only tab and line breaks are allowed.', $index + 1);
                }
            }
            if ($type === 'command' && array_key_exists('timeout_seconds', $config)) {
                $timeout = $config['timeout_seconds'];
                if (! is_int($timeout) && ! (is_string($timeout) && ctype_digit($timeout))) {
                    return sprintf('Command timeout_seconds must be a whole number (rule %d).', $index + 1);
                }
                if ((int) $timeout < self::MIN_TIMEOUT_SECONDS || (int) $timeout > self::MAX_TIMEOUT_SECONDS) {
                    return sprintf('Command timeout_seconds must be between %d and %d (rule %d).', self::MIN_TIMEOUT_SECONDS, self::MAX_TIMEOUT_SECONDS, $index + 1);
                }
            }
        }

        return null;
    }
}
