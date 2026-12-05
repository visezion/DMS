<?php

namespace App\Support;

/** Code 39 barcode as inline SVG (no dependency, no external request). Scannable by any 1D scanner. */
class Code39
{
    private const PATTERNS = [
        '0' => 'nnnwwnwnn', '1' => 'wnnwnnnnw', '2' => 'nnwwnnnnw', '3' => 'wnwwnnnnn', '4' => 'nnnwwnnnw', '5' => 'wnnwwnnnn',
        '6' => 'nnwwwnnnn', '7' => 'nnnwnnwnw', '8' => 'wnnwnnwnn', '9' => 'nnwwnnwnn', 'A' => 'wnnnnwnnw', 'B' => 'nnwnnwnnw',
        'C' => 'wnwnnwnnn', 'D' => 'nnnnwwnnw', 'E' => 'wnnnwwnnn', 'F' => 'nnwnwwnnn', 'G' => 'nnnnnwwnw', 'H' => 'wnnnnwwnn',
        'I' => 'nnwnnwwnn', 'J' => 'nnnnwwwnn', 'K' => 'wnnnnnnww', 'L' => 'nnwnnnnww', 'M' => 'wnwnnnnwn', 'N' => 'nnnnwnnww',
        'O' => 'wnnnwnnwn', 'P' => 'nnwnwnnwn', 'Q' => 'nnnnnnwww', 'R' => 'wnnnnnwwn', 'S' => 'nnwnnnwwn', 'T' => 'nnnnwnwwn',
        'U' => 'wwnnnnnnw', 'V' => 'nwwnnnnnw', 'W' => 'wwwnnnnnn', 'X' => 'nwnnwnnnw', 'Y' => 'wwnnwnnnn', 'Z' => 'nwwnwnnnn',
        '-' => 'nwnnnnwnw', '.' => 'wwnnnnwnn', ' ' => 'nwwnnnwnn', '$' => 'nwnwnwnnn', '/' => 'nwnwnnnwn', '+' => 'nwnnnwnwn',
        '%' => 'nnnwnwnwn', '*' => 'nwnnwnwnn',
    ];

    public static function supports(string $text): bool
    {
        $text = strtoupper($text);

        return $text !== '' && strlen($text) <= 40 && strspn($text, implode('', array_diff(array_keys(self::PATTERNS), ['*']))) === strlen($text);
    }

    /** @return string SVG markup, or an empty string if the text has characters Code 39 cannot carry. */
    public static function svg(string $text, int $height = 50, int $narrow = 2): string
    {
        $text = strtoupper($text);
        if (! self::supports($text)) {
            return '';
        }
        $wide = $narrow * 3;
        $x = 10;
        $bars = '';
        foreach (str_split('*'.$text.'*') as $ci => $char) {
            foreach (str_split(self::PATTERNS[$char]) as $i => $w) {
                $width = $w === 'w' ? $wide : $narrow;
                if ($i % 2 === 0) {
                    $bars .= '<rect x="'.$x.'" y="0" width="'.$width.'" height="'.$height.'" fill="#000"/>';
                }
                $x += $width;
            }
            $x += $narrow; // inter-character gap
        }
        $total = $x + 10 - $narrow;

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$total.' '.$height.'" width="'.$total.'" height="'.$height.'" role="img" aria-label="Barcode '.e($text).'"><rect width="100%" height="100%" fill="#fff"/>'.$bars.'</svg>';
    }
}
