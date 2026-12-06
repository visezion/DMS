<?php

namespace App\Services\GroupPolicy;

use InvalidArgumentException;

/**
 * Reads a Registry.pol file (the "PReg" format of the Administrative Template part of a GPO, found in a GPMC backup under
 * DomainSysvol\GPO\Machine or \User). Each entry is [key;value;type;size;data] in UTF-16LE. Only the value types DMS writes
 * (REG_SZ, REG_EXPAND_SZ, REG_DWORD, REG_QWORD) are returned; deletion markers (**del., **delvals.) and other types are counted
 * as skipped.
 */
final class GpoRegistryPol
{
    private const TYPES = [1 => 'REG_SZ', 2 => 'REG_EXPAND_SZ', 4 => 'REG_DWORD', 11 => 'REG_QWORD'];

    public const MAX_BYTES = 4 * 1024 * 1024;

    /** @return array{entries:list<GpoRegistryEntry>,skipped:int} */
    public static function parse(string $bytes, string $class): array
    {
        $class = strtoupper($class);
        if (! in_array($class, ['MACHINE', 'USER'], true)) {
            throw new InvalidArgumentException('Choose whether the file holds Computer (Machine) or User settings.');
        }
        if (strlen($bytes) > self::MAX_BYTES || strlen($bytes) < 8 || substr($bytes, 0, 4) !== 'PReg' || unpack('V', substr($bytes, 4, 4))[1] !== 1) {
            throw new InvalidArgumentException('This is not a Registry.pol file (it must start with the PReg signature, version 1).');
        }
        $entries = [];
        $skipped = 0;
        $pos = 8;
        $len = strlen($bytes);
        while ($pos < $len) {
            if (substr($bytes, $pos, 2) !== "[\x00") {
                throw new InvalidArgumentException('The Registry.pol file is damaged near byte '.$pos.'.');
            }
            $pos += 2;
            $key = self::string($bytes, $pos);
            $value = self::string($bytes, $pos);
            if ($pos + 10 > $len) {
                throw new InvalidArgumentException('The Registry.pol file ends in the middle of an entry.');
            }
            $type = unpack('V', substr($bytes, $pos, 4))[1];
            $pos += 6; // type and ";"
            $size = unpack('V', substr($bytes, $pos, 4))[1];
            $pos += 6; // size and ";"
            if ($size > $len - $pos) {
                throw new InvalidArgumentException('The Registry.pol file has an entry larger than the file.');
            }
            $raw = substr($bytes, $pos, $size);
            $pos += $size;
            if (substr($bytes, $pos, 2) !== "]\x00") {
                throw new InvalidArgumentException('The Registry.pol file is damaged near byte '.$pos.'.');
            }
            $pos += 2;

            if (! isset(self::TYPES[$type]) || $value === '' || str_starts_with($value, '**')) {
                $skipped++;

                continue;
            }
            $data = match (self::TYPES[$type]) {
                'REG_DWORD' => strlen($raw) >= 4 ? unpack('V', substr($raw, 0, 4))[1] : 0,
                'REG_QWORD' => strlen($raw) >= 8 ? unpack('P', substr($raw, 0, 8))[1] : 0,
                default => rtrim((string) mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE'), "\0"),
            };
            $entries[] = new GpoRegistryEntry($class, $key, $value, self::TYPES[$type], $data);
        }

        return ['entries' => $entries, 'skipped' => $skipped];
    }

    /** A UTF-16LE string ended by a NUL character, followed by ";". */
    private static function string(string $bytes, int &$pos): string
    {
        $end = $pos;
        while ($end + 1 < strlen($bytes) && substr($bytes, $end, 2) !== "\x00\x00") {
            $end += 2;
        }
        $text = (string) mb_convert_encoding(substr($bytes, $pos, $end - $pos), 'UTF-8', 'UTF-16LE');
        $pos = $end + 4; // NUL and ";"

        return $text;
    }

    /** Writes entries as a Registry.pol file (used by tests and the export). @param list<GpoRegistryEntry> $entries */
    public static function encode(array $entries): string
    {
        $codes = array_flip(self::TYPES);
        $out = 'PReg'.pack('V', 1);
        $u = fn (string $s) => mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')."\x00\x00";
        $sep = mb_convert_encoding(';', 'UTF-16LE', 'UTF-8');
        foreach ($entries as $e) {
            $data = match ($e->type) {
                'REG_DWORD' => pack('V', (int) $e->data),
                'REG_QWORD' => pack('P', (int) $e->data),
                default => $u((string) $e->data),
            };
            $out .= "[\x00".$u($e->keyname).$sep.$u($e->valuename).$sep.pack('V', $codes[$e->type] ?? 1).$sep.pack('V', strlen($data)).$sep.$data."]\x00";
        }

        return $out;
    }
}
