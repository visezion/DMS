<?php

namespace App\Services\GroupPolicy;

/**
 * One registry-based policy setting in a GPO, in samba-tool's JSON shape: class MACHINE (HKLM) or USER (HKCU), a key relative
 * to that hive, a value name, a type and the data.
 */
final class GpoRegistryEntry
{
    public const EDITABLE_TYPES = ['REG_SZ', 'REG_EXPAND_SZ', 'REG_DWORD', 'REG_QWORD'];

    public function __construct(
        public readonly string $class,
        public readonly string $keyname,
        public readonly string $valuename,
        public readonly string $type,
        public readonly mixed $data,
    ) {
    }

    /** Identity of the setting regardless of its value: class, key and value name (case-insensitive, as Windows treats them). */
    public function key(): string
    {
        return $this->class.'|'.strtolower($this->keyname).'|'.strtolower($this->valuename);
    }

    /** Entries DMS shows but never writes: other value types and the "**del." / "**delvals." markers. */
    public function readOnly(): bool
    {
        return ! in_array($this->type, self::EDITABLE_TYPES, true) || str_starts_with($this->valuename, '**');
    }

    public function sameValue(self $other): bool
    {
        return $this->type === $other->type && (string) (is_array($this->data) ? json_encode($this->data) : $this->data) === (string) (is_array($other->data) ? json_encode($other->data) : $other->data);
    }

    public function hive(): string
    {
        return $this->class === 'USER' ? 'HKCU' : 'HKLM';
    }

    /** @return array{keyname:string,valuename:string,class:string,type:string,data:mixed} */
    public function toArray(): array
    {
        return ['keyname' => $this->keyname, 'valuename' => $this->valuename, 'class' => $this->class, 'type' => $this->type, 'data' => $this->data];
    }

    public static function fromArray(array $a): self
    {
        return new self(strtoupper((string) ($a['class'] ?? '')), (string) ($a['keyname'] ?? ''), (string) ($a['valuename'] ?? ''), strtoupper((string) ($a['type'] ?? '')), $a['data'] ?? null);
    }
}
