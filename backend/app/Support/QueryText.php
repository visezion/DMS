<?php

namespace App\Support;

use Illuminate\Http\Request;

/** Reads a query-string value as text; an array value (?x[]=1) or a missing one gives the default instead of a 500. */
final class QueryText
{
    public static function get(Request $request, string $key, string $default = ''): string
    {
        $value = $request->query($key, $default);

        return is_string($value) ? $value : (is_int($value) || is_float($value) ? (string) $value : $default);
    }
}
