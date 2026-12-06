<?php

namespace App\Services\Policies;

/**
 * Masks obvious secrets in command text before it is shown (policy pages, job pages), audited or kept in a job result.
 * It is for DISPLAY only: the signed job payload sent to the agent still carries the real command.
 *
 * Covered: "-Password x" / "-Pwd x" / "-Token x" style switches, "password=x" / "secret: x" / "api_key=x" assignments,
 * MSBuild-style "/p:x" and "/pwd:x" and "/password:x" switches, ConvertTo-SecureString 'x', net user NAME password,
 * "Authorization: Bearer x", "https://user:pass@host" and the --password/--token long options.
 */
class PolicyCommandRedactor
{
    public const MASK = '********';

    /** Words that name a secret. */
    private const SECRET_WORDS = 'password|passwd|pwd|pass|secret|token|apikey|api[_-]?key|access[_-]?key|client[_-]?secret|credential|passphrase';

    /** @var array<int,array{0:string,1:string}>|null */
    private static ?array $rules = null;

    public static function redact(?string $text): string
    {
        $text = (string) $text;
        if ($text === '') {
            return '';
        }
        foreach (self::rules() as [$pattern, $replacement]) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        return $text;
    }

    /** Redacts every string in a nested array (job results, payloads shown to people). Keys that name a secret are masked whole. */
    public static function redactDeep(mixed $value, ?string $key = null): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $item) {
                $out[$k] = self::redactDeep($item, is_string($k) ? $k : null);
            }

            return $out;
        }
        if (is_string($value)) {
            if ($key !== null && $value !== '' && preg_match('/^(?:'.self::SECRET_WORDS.')$/i', $key) === 1) {
                return self::MASK;
            }

            return self::redact($value);
        }

        return $value;
    }

    /**
     * A person edits a rule on a page that showed it masked and saves it: wherever the submitted text is exactly the masked form of what is
     * stored, the stored text is kept. Without this, saving an untouched command would overwrite the real secret with the mask.
     */
    public static function restoreMasked(mixed $submitted, mixed $stored): mixed
    {
        if (is_array($submitted) && is_array($stored)) {
            foreach ($submitted as $key => $value) {
                if (array_key_exists($key, $stored)) {
                    $submitted[$key] = self::restoreMasked($value, $stored[$key]);
                }
            }

            return $submitted;
        }
        if (is_string($submitted) && is_string($stored) && $submitted !== $stored && str_contains($submitted, self::MASK) && self::redact($stored) === $submitted) {
            return $stored;
        }

        return $submitted;
    }

    /** True when redaction changes the text (used by tests and by the classifier to flag a secret in a command). */
    public static function containsSecret(string $text): bool
    {
        return self::redact($text) !== $text;
    }

    /** @return array<int,array{0:string,1:string}> */
    private static function rules(): array
    {
        if (self::$rules !== null) {
            return self::$rules;
        }
        $mask = self::MASK;
        $words = self::SECRET_WORDS;

        return self::$rules = [
            // ConvertTo-SecureString 'plain' / "plain" / plain
            ['/(ConvertTo-SecureString\s+(?:-String\s+)?)(?:"[^"]*"|\'[^\']*\'|[^\s|;]+)/i', '$1\''.$mask.'\''],
            // PowerShell / generic switches: -Password x, -Pwd:"x y", --password=x, --token x
            ['/(\s--?(?:'.$words.')(?:[:=\s]+))(?:"[^"]*"|\'[^\']*\'|[^\s|;&]+)/i', '$1'.$mask],
            // MSBuild / msiexec style: /p:x /pwd:x /password:x /pass=x
            // ("/p:Name=value" is an MSBuild property, not a password: only "/p:value" is masked)
            ['/(\s\/p:)(?![^\s]*=)(?:"[^"]*"|\'[^\']*\'|[^\s|;&]+)/i', '$1'.$mask],
            ['/(\s\/(?:'.$words.')[:=])(?:"[^"]*"|\'[^\']*\'|[^\s|;&]+)/i', '$1'.$mask],
            // assignments: password=x, secret: "x", api_key = x, $password = 'x'
            ['/(\b(?:'.$words.')\b["\']?\s*[:=]\s*)(?:"[^"]*"|\'[^\']*\'|[^\s|;&,]+)/i', '$1'.$mask],
            // net user NAME password  /  net use \\\\host\\share password /user:NAME
            ['/(\bnet\s+user\s+\S+\s+)(?!\/)(?:"[^"]*"|\S+)/i', '$1'.$mask],
            ['/(\bnet\s+use\s+\S+\s+)(?!\/)(?:"[^"]*"|\S+)(?=\s+\/user|\s*$)/i', '$1'.$mask],
            // Authorization headers
            ['/(\bAuthorization:\s*(?:Bearer|Basic)\s+)[A-Za-z0-9._~+\/=-]+/i', '$1'.$mask],
            // secrets in URLs: https://user:pass@host
            ['/(\b[a-z][a-z0-9+.-]*:\/\/[^\s:\/@]+:)[^\s@\/]+(@)/i', '$1'.$mask.'$2'],
        ];
    }
}
