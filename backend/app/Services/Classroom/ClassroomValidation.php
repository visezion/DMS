<?php

namespace App\Services\Classroom;

/**
 * Lists typed into a room profile end up in the hosts file and in browser policy on the PCs, so they are strictly checked here and again by the agent.
 * Bare domain names only: no schemes, paths, ports, IP addresses, wildcards other than a leading "*.", or control characters.
 */
final class ClassroomValidation
{
    public const MAX_ENTRIES = 500;

    /** @return list<string> */
    public static function domains(string $text): array
    {
        $out = [];
        foreach (self::split($text) as $raw) {
            $d = strtolower(trim($raw));
            if (str_starts_with($d, '*.')) {
                $d = substr($d, 2);
            }
            if (preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d) !== 1) {
                throw new ClassroomException('invalid_domain', '"'.mb_substr($raw, 0, 40).'" is not a valid domain name. Use names such as example.com (no http://, paths, ports or IP addresses).');
            }
            $out[$d] = $d;
        }

        return array_values($out);
    }

    /** @return list<string> */
    public static function processes(string $text): array
    {
        $out = [];
        foreach (self::split($text) as $raw) {
            $p = trim($raw);
            if (str_ends_with(strtolower($p), '.exe')) {
                $p = substr($p, 0, -4);
            }
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._+()-]{0,63}$/', $p) !== 1) {
                throw new ClassroomException('invalid_program', '"'.mb_substr($raw, 0, 40).'" is not a valid program name. Use the file name only, such as chrome.exe.');
            }
            $out[strtolower($p)] = $p;
        }

        return array_values($out);
    }

    /** @return list<string> */
    private static function split(string $text): array
    {
        $items = preg_split('/[\r\n,;]+/', $text) ?: [];
        $items = array_values(array_filter(array_map('trim', $items), fn ($s) => $s !== ''));
        if (count($items) > self::MAX_ENTRIES) {
            throw new ClassroomException('too_many_entries', 'A list can have at most '.self::MAX_ENTRIES.' entries.');
        }

        return $items;
    }
}
