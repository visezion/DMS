<?php

namespace App\Services\GroupPolicy;

use Carbon\CarbonImmutable;

/** A Group Policy object as the directory describes it (groupPolicyContainer). */
final class GpoRecord
{
    /** Client-side extension of registry-based settings (Administrative Templates), the part DMS edits. */
    public const REGISTRY_CSE = '{35378EAC-683F-11D2-A89A-00C04FBBCFA2}';

    /** Names of well-known client-side extensions, for "this GPO also has …" notes. */
    private const CSE_NAMES = [
        '{827D319E-6EAC-11D2-A4EA-00C04F79F83A}' => 'security settings',
        '{B1BE8D72-6EAC-11D2-A4EA-00C04F79F83A}' => 'EFS recovery',
        '{42B5FAAE-6536-11D2-AE5A-0000F87571E3}' => 'scripts',
        '{C6DC5466-785A-11D2-84D0-00C04FB169F7}' => 'software installation',
        '{25537BA6-77A8-11D2-9B6C-0000F8080861}' => 'folder redirection',
        '{5794DAFD-BE60-433F-88A2-1A31939AC01F}' => 'drive maps (preferences)',
    ];

    public function __construct(
        public readonly string $guid,
        public readonly string $dn,
        public readonly string $name,
        public readonly int $flags,
        public readonly int $versionNumber,
        public readonly ?CarbonImmutable $created,
        public readonly ?CarbonImmutable $changed,
        public readonly string $machineExtensions,
        public readonly string $userExtensions,
    ) {
    }

    public function computerEnabled(): bool
    {
        return ($this->flags & GpoRules::FLAG_COMPUTER_DISABLED) === 0;
    }

    public function userEnabled(): bool
    {
        return ($this->flags & GpoRules::FLAG_USER_DISABLED) === 0;
    }

    public function computerVersion(): int
    {
        return $this->versionNumber & 0xFFFF;
    }

    public function userVersion(): int
    {
        return ($this->versionNumber >> 16) & 0xFFFF;
    }

    public function isProtected(): bool
    {
        return GpoRules::isProtected($this->guid);
    }

    /** Settings kinds this GPO holds that DMS shows but does not edit (security settings, scripts, …). @return list<string> */
    public function otherSettings(): array
    {
        $out = [];
        foreach ([$this->machineExtensions, $this->userExtensions] as $names) {
            // Each "[{CSE}{tool}…]" group starts with the client-side extension GUID.
            preg_match_all('/\[(\{[0-9A-F-]{36}\})/i', $names, $m);
            foreach ($m[1] as $cse) {
                $cse = strtoupper($cse);
                if ($cse !== self::REGISTRY_CSE) {
                    $out[] = self::CSE_NAMES[$cse] ?? 'other settings';
                }
            }
        }

        return array_values(array_unique($out));
    }

    public function toArray(): array
    {
        return [
            'guid' => $this->guid, 'dn' => $this->dn, 'name' => $this->name, 'flags' => $this->flags, 'version' => $this->versionNumber,
            'created' => $this->created?->toIso8601String(), 'changed' => $this->changed?->toIso8601String(),
            'machine_exts' => $this->machineExtensions, 'user_exts' => $this->userExtensions,
        ];
    }

    public static function fromArray(array $a): self
    {
        return new self(
            (string) $a['guid'], (string) $a['dn'], (string) $a['name'], (int) $a['flags'], (int) $a['version'],
            isset($a['created']) ? CarbonImmutable::parse($a['created']) : null, isset($a['changed']) ? CarbonImmutable::parse($a['changed']) : null,
            (string) ($a['machine_exts'] ?? ''), (string) ($a['user_exts'] ?? ''),
        );
    }
}
