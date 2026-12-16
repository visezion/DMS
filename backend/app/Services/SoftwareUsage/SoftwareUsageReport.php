<?php

namespace App\Services\SoftwareUsage;

use App\Models\Device;
use App\Models\SoftwareUsage\LicensedProgram;
use App\Models\SoftwareUsage\SoftwareUsageDaily;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * The numbers of the Software usage pages, worked out from software_usage_daily and the software inventory (devices.tags.inventory.
 * installed_software). "Used" means the program ran at least one minute (or was started) on that PC in the period.
 *
 * Honesty rules: installed counts need the installed-software name text of the licensed program and a PC with an inventory, else they
 * are null (shown as "unknown"); a PC that does not report usage (agent older than 1.14.0) is never listed as "installed but unused";
 * and the suggested seat count is the busiest day scaled up by the share of PCs that report.
 */
final class SoftwareUsageReport
{
    public const PERIODS = [30, 90, 365];

    public static function periodDays(mixed $value): int
    {
        $days = (int) $value;

        return in_array($days, self::PERIODS, true) ? $days : 30;
    }

    /** First day (inclusive) of a period that ends today. */
    public static function from(int $days): string
    {
        return now()->startOfDay()->subDays($days - 1)->toDateString();
    }

    /**
     * @return array{enrolled:int,reporting:int,reporting_ids:list<string>}
     */
    public function coverage(int $days): array
    {
        $ids = SoftwareUsageDaily::query()->where('day', '>=', self::from($days))->distinct()->pluck('device_id')->map(fn ($i) => (string) $i)->all();

        return ['enrolled' => Device::query()->count(), 'reporting' => count($ids), 'reporting_ids' => $ids];
    }

    /** The usage rows of a licensed program in the period (used = at least a minute or a launch). */
    public function usageQuery(LicensedProgram $program, int $days): Builder
    {
        $exes = $program->exeNames();
        $query = SoftwareUsageDaily::query()->where('day', '>=', self::from($days))
            ->where(fn (Builder $q) => $q->where('minutes', '>', 0)->orWhere('launches', '>', 0));
        $query->whereRaw('lower(exe) in ('.implode(',', array_fill(0, max(1, count($exes)), '?')).')', $exes === [] ? [''] : $exes);
        $path = mb_strtolower(trim((string) $program->match_path_contains));
        if ($path !== '') {
            $query->whereRaw("lower(path) like ? escape '!'", ['%'.self::likeEscape($path).'%']);
        }

        return $query;
    }

    /**
     * Installed-software names per PC that has a software inventory (lower-cased): [device id => list of names].
     *
     * @return array<string,list<string>>
     */
    public function inventoryNames(): array
    {
        return Cache::remember('software-usage.inventory.'.(Tenancy::currentId() ?? 'platform'), 600, fn () => $this->scanInventoryNames());
    }

    /** @return array<string,list<string>> */
    private function scanInventoryNames(): array
    {
        $out = [];
        foreach (Device::query()->select(['id', 'tags'])->cursor() as $device) {
            $tags = is_array($device->tags) ? $device->tags : [];
            $names = [];
            foreach ((array) data_get($tags, 'inventory.installed_software', []) as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $name = mb_strtolower(trim((string) ($row['name'] ?? $row['display_name'] ?? '')));
                if ($name !== '') {
                    $names[] = $name;
                }
            }
            if ($names !== []) {
                $out[(string) $device->id] = $names;
            }
        }

        return $out;
    }

    /**
     * The PCs that have the program installed according to the inventory, or null when that cannot be known (no installed-software
     * name given for the program, or no PC has an inventory).
     *
     * @param  array<string,list<string>>  $inventory
     * @return list<string>|null
     */
    public function installedOn(LicensedProgram $program, array $inventory): ?array
    {
        $needle = mb_strtolower(trim((string) $program->match_name_contains));
        if ($needle === '' || $inventory === []) {
            return null;
        }
        $ids = [];
        foreach ($inventory as $deviceId => $names) {
            foreach ($names as $name) {
                if (str_contains($name, $needle)) {
                    $ids[] = (string) $deviceId;
                    break;
                }
            }
        }

        return $ids;
    }

    /**
     * Everything about one licensed program in the period.
     *
     * @param  array{enrolled:int,reporting:int,reporting_ids:list<string>}  $coverage
     * @param  array<string,list<string>>  $inventory
     * @return array<string,mixed>
     */
    public function summarize(LicensedProgram $program, int $days, array $coverage, array $inventory): array
    {
        $base = $this->usageQuery($program, $days);
        $perDay = (clone $base)->selectRaw('day, count(distinct device_id) as pcs, sum(minutes) as minutes')->groupBy('day')->orderBy('day')->get();
        $perPc = (clone $base)->selectRaw('device_id, sum(minutes) as minutes, sum(launches) as launches, max(day) as last_day')->groupBy('device_id')->get();

        $usedIds = $perPc->pluck('device_id')->map(fn ($i) => (string) $i)->all();
        $minutes = (int) $perDay->sum('minutes');
        $peak = (int) ($perDay->max('pcs') ?? 0);
        $installed = $this->installedOn($program, $inventory);
        $unusedIds = $installed === null ? null : array_values(array_diff(array_intersect($installed, $coverage['reporting_ids']), $usedIds));
        $suggested = $this->suggestedSeats($peak, $coverage);
        $seats = $program->seats_owned;
        $cost = $program->cost_per_seat !== null ? (float) $program->cost_per_seat : null;
        $spare = ($seats !== null && $suggested !== null) ? max(0, $seats - $suggested) : null;

        return [
            'program' => $program,
            'seats_owned' => $seats,
            'installed_pcs' => $installed === null ? null : count($installed),
            'installed_ids' => $installed,
            'used_pcs' => count($usedIds),
            'total_hours' => round($minutes / 60, 1),
            'peak_pcs' => $peak,
            'unused_installed_pcs' => $unusedIds === null ? null : count($unusedIds),
            'unused_installed_ids' => $unusedIds,
            'suggested_seats' => $suggested,
            'spare_seats' => $spare,
            'possible_saving' => ($spare !== null && $spare > 0 && $cost !== null) ? round($spare * $cost, 2) : null,
            'per_day' => $perDay,
            'per_pc' => $perPc,
        ];
    }

    /**
     * The busiest day's number of PCs, scaled up by enrolled/reporting when only some PCs report, rounded up. Null when no PC reports
     * (nothing to base a number on).
     *
     * @param  array{enrolled:int,reporting:int}  $coverage
     */
    public function suggestedSeats(int $peak, array $coverage): ?int
    {
        if ($coverage['reporting'] <= 0) {
            return null;
        }
        if ($coverage['enrolled'] <= $coverage['reporting']) {
            return $peak;
        }

        return min($coverage['enrolled'], (int) ceil($peak * $coverage['enrolled'] / $coverage['reporting']));
    }

    /**
     * One summary per licensed program.
     *
     * @return array{rows:list<array<string,mixed>>,coverage:array<string,mixed>}
     */
    public function summaries(int $days): array
    {
        $coverage = $this->coverage($days);
        $inventory = $this->inventoryNames();
        $rows = [];
        foreach (LicensedProgram::query()->orderBy('name')->get() as $program) {
            $row = $this->summarize($program, $days, $coverage, $inventory);
            unset($row['per_day'], $row['per_pc'], $row['installed_ids'], $row['unused_installed_ids']);
            $rows[] = $row;
        }

        return ['rows' => $rows, 'coverage' => $coverage];
    }

    /**
     * Top programs by hours across all PCs, grouped by exe file name.
     *
     * @return list<object>
     */
    public function allPrograms(int $days, string $search = '', int $limit = 200): array
    {
        $query = SoftwareUsageDaily::query()->where('day', '>=', self::from($days))
            ->selectRaw('lower(exe) as exe_key, max(exe) as exe, max(product) as product, max(publisher) as publisher, count(distinct device_id) as pcs, sum(minutes) as minutes, sum(launches) as launches')
            ->groupByRaw('lower(exe)')->orderByRaw('sum(minutes) desc')->orderByRaw('lower(exe)')->limit($limit);
        $search = mb_strtolower(trim($search));
        if ($search !== '') {
            $like = '%'.self::likeEscape($search).'%';
            $query->where(fn (Builder $q) => $q->whereRaw("lower(exe) like ? escape '!'", [$like])->orWhereRaw("lower(product) like ? escape '!'", [$like])->orWhereRaw("lower(publisher) like ? escape '!'", [$like]));
        }

        return $query->get()->all();
    }

    /**
     * Programs used on one PC, most hours first.
     *
     * @return list<object>
     */
    public function forDevice(Device $device, int $days = 30, int $limit = 10): array
    {
        return SoftwareUsageDaily::query()->where('device_id', $device->id)->where('day', '>=', self::from($days))
            ->selectRaw('lower(exe) as exe_key, max(exe) as exe, max(product) as product, sum(minutes) as minutes, sum(launches) as launches, max(day) as last_day')
            ->groupByRaw('lower(exe)')->orderByRaw('sum(minutes) desc')->orderByRaw('lower(exe)')->limit($limit)->get()->all();
    }

    /** Licensed program names whose exe list contains this exe (for the "tracked" mark on the all programs tab). */
    public function trackedExes(): array
    {
        $map = [];
        foreach (LicensedProgram::query()->get() as $program) {
            foreach ($program->exeNames() as $exe) {
                $map[$exe][] = (string) $program->name;
            }
        }

        return $map;
    }

    private static function likeEscape(string $text): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text);
    }
}
