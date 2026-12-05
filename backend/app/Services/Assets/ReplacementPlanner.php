<?php

namespace App\Services\Assets;

use App\Models\Assets\Asset;
use Illuminate\Support\Collection;

/**
 * Replacement and upgrade planning. There are NO built-in thresholds: an administrator sets the ones that match the
 * organisation (settings key assets.replacement), and only the criteria that are set are evaluated. An asset whose data
 * is missing for a criterion (no purchase date, no inventory) is listed as "unknown" rather than guessed.
 */
class ReplacementPlanner
{
    public const KEYS = ['max_age_years', 'warranty_within_days', 'min_ram_gb', 'min_disk_gb', 'license_warn_days'];

    /** @return array<string,mixed> */
    public function thresholds(): array
    {
        $s = Settings::get('assets.replacement');

        return array_intersect_key($s, array_flip(self::KEYS)) + array_fill_keys(self::KEYS, null) + ['flag_expired_warranty' => (bool) ($s['flag_expired_warranty'] ?? false)];
    }

    /** @param array<string,mixed> $input */
    public function save(array $input): void
    {
        $out = [];
        foreach (self::KEYS as $key) {
            $v = $input[$key] ?? null;
            $out[$key] = $v === null || $v === '' ? null : max(0, (float) $v);
            if ($out[$key] !== null && $key !== 'max_age_years') {
                $out[$key] = (int) $out[$key];
            }
        }
        $out['flag_expired_warranty'] = (bool) ($input['flag_expired_warranty'] ?? false);
        Settings::put('assets.replacement', $out);
    }

    /** @return Collection<int,array{asset:Asset,reasons:array<int,string>,unknown:array<int,string>,age_years:?float}> */
    public function plan(): Collection
    {
        $t = $this->thresholds();
        $today = now()->startOfDay();

        return Asset::query()->whereIn('kind', ['computer', 'server'])->whereIn('status', ['in_stock', 'deployed', 'in_repair'])->orderBy('asset_tag')->get()
            ->map(function (Asset $asset) use ($t, $today): array {
                $reasons = $unknown = [];
                $age = $asset->purchase_date ? round($asset->purchase_date->copy()->startOfDay()->diffInDays($today) / 365.25, 1) : null;
                if ($t['max_age_years'] !== null) {
                    if ($age === null) {
                        $unknown[] = 'age (no purchase date)';
                    } elseif ($age >= (float) $t['max_age_years']) {
                        $reasons[] = "older than {$t['max_age_years']} years ({$age})";
                    }
                }
                if ($t['warranty_within_days'] !== null || $t['flag_expired_warranty']) {
                    if ($asset->warranty_end === null) {
                        $unknown[] = 'warranty (no end date)';
                    } else {
                        $days = (int) floor($today->diffInDays($asset->warranty_end->copy()->startOfDay(), false));
                        if ($days < 0 && $t['flag_expired_warranty']) {
                            $reasons[] = 'warranty ended '.abs($days).' day(s) ago';
                        } elseif ($days >= 0 && $t['warranty_within_days'] !== null && $days <= (int) $t['warranty_within_days']) {
                            $reasons[] = "warranty ends in {$days} day(s)";
                        }
                    }
                }
                $specs = (array) ($asset->specs ?? []);
                foreach (['min_ram_gb' => ['ram_gb', 'RAM', 'GB'], 'min_disk_gb' => ['disk_gb', 'disk', 'GB']] as $setting => [$spec, $label, $unit]) {
                    if ($t[$setting] === null) {
                        continue;
                    }
                    if (! isset($specs[$spec])) {
                        $unknown[] = "{$label} (no inventory)";
                    } elseif ((float) $specs[$spec] < (float) $t[$setting]) {
                        $reasons[] = "{$label} {$specs[$spec]} {$unit} is below {$t[$setting]} {$unit}";
                    }
                }

                return ['asset' => $asset, 'reasons' => $reasons, 'unknown' => $unknown, 'age_years' => $age];
            });
    }
}
