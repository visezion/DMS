<?php

namespace App\Services\Identity\Webauthn;

/**
 * Just enough CBOR (RFC 8949) for WebAuthn: unsigned and negative integers, byte and text strings, arrays, maps, and the
 * simple values false/true/null. Indefinite lengths, tags and floats are refused (WebAuthn does not use them in the parts
 * DMS reads). Nesting depth is capped.
 */
final class Cbor
{
    /**
     * Decodes the first item of $data.
     *
     * @return array{0:mixed,1:int} the value and the number of bytes consumed
     *
     * @throws WebauthnException
     */
    public static function decodeFirst(string $data, int $offset = 0): array
    {
        $o = $offset;
        $value = self::item($data, $o, 0);

        return [$value, $o - $offset];
    }

    public static function decode(string $data): mixed
    {
        [$value, $used] = self::decodeFirst($data);
        if ($used !== strlen($data)) {
            throw new WebauthnException('Unexpected trailing data in the key response.');
        }

        return $value;
    }

    private static function item(string $d, int &$o, int $depth): mixed
    {
        if ($depth > 8 || $o >= strlen($d)) {
            throw new WebauthnException('The key response is malformed.');
        }
        $initial = ord($d[$o++]);
        $major = $initial >> 5;
        $info = $initial & 0x1f;
        if ($major === 7) {
            return match ($info) {
                20 => false, 21 => true, 22 => null,
                default => throw new WebauthnException('Unsupported value in the key response.'),
            };
        }
        $len = self::argument($d, $o, $info);
        switch ($major) {
            case 0:
                return $len;
            case 1:
                return -1 - $len;
            case 2:
            case 3:
                if ($len > strlen($d) - $o) {
                    throw new WebauthnException('The key response is truncated.');
                }
                $s = substr($d, $o, $len);
                $o += $len;

                return $s;
            case 4:
                if ($len > 1024) {
                    throw new WebauthnException('The key response is too large.');
                }
                $out = [];
                for ($i = 0; $i < $len; $i++) {
                    $out[] = self::item($d, $o, $depth + 1);
                }

                return $out;
            case 5:
                if ($len > 256) {
                    throw new WebauthnException('The key response is too large.');
                }
                $out = [];
                for ($i = 0; $i < $len; $i++) {
                    $k = self::item($d, $o, $depth + 1);
                    if (! is_int($k) && ! is_string($k)) {
                        throw new WebauthnException('Unsupported map key in the key response.');
                    }
                    $out[$k] = self::item($d, $o, $depth + 1);
                }

                return $out;
            default:
                throw new WebauthnException('Unsupported value in the key response.');
        }
    }

    private static function argument(string $d, int &$o, int $info): int
    {
        if ($info < 24) {
            return $info;
        }
        $bytes = match ($info) {24 => 1, 25 => 2, 26 => 4, 27 => 8, default => throw new WebauthnException('Unsupported length in the key response.')};
        if ($o + $bytes > strlen($d)) {
            throw new WebauthnException('The key response is truncated.');
        }
        $v = 0;
        for ($i = 0; $i < $bytes; $i++) {
            $v = ($v << 8) | ord($d[$o++]);
        }
        if ($v < 0) {
            throw new WebauthnException('Unsupported length in the key response.');
        }

        return $v;
    }
}
