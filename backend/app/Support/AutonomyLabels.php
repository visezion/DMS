<?php

namespace App\Support;

use Illuminate\Support\Str;

/** Words for the keys of the autonomous-response pages (statuses, trigger types). */
final class AutonomyLabels
{
    /** A decision status as a capitalised phrase: "generated" becomes "Generated", "pending_approval" "Pending Approval". */
    public static function status(?string $value, string $empty = ''): string
    {
        $value = trim((string) $value);

        return $value === '' ? $empty : Str::headline($value);
    }

    /**
     * The generated rationale ("Confidence 68.00 because malware_detected is elevated, telemetry corroboration is 60, and notify_admin is
     * low with current policy alignment 80.") split into its parts, or null for any other text (an AI model's own sentence).
     *
     * @return array{confidence:string,trigger:string,telemetry:string,action:string,safety:string,alignment:string}|null
     */
    public static function parseRationale(string $text): ?array
    {
        if (! preg_match('/^Confidence (\d+(?:\.\d+)?)%? because (\S+) is elevated, telemetry corroboration is (\d+(?:\.\d+)?), and (\S+) is (\S+) with current policy alignment (\d+(?:\.\d+)?)\.?$/', trim($text), $m)) {
            return null;
        }

        return ['confidence' => $m[1], 'trigger' => $m[2], 'telemetry' => $m[3], 'action' => $m[4], 'safety' => $m[5], 'alignment' => $m[6]];
    }
}
