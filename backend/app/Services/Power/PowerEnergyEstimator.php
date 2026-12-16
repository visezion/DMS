<?php

namespace App\Services\Power;

use App\Models\Power\PowerSchedule;
use App\Models\Power\PowerScheduleRun;
use Carbon\CarbonImmutable;
use App\Support\Tenancy;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * An estimate, never a measurement, of the electricity saved by shutdowns the PCs confirmed.
 *
 * For each confirmed shutdown the PC counts as off from the moment the shutdown was due on the PC (when the PC reported it
 * scheduled, plus the warning delay) until the earliest of: the next scheduled wake of a schedule that covers the PC, the first
 * check-in DMS saw after that moment, and 24 hours. Hours off x the watts you set per PC = kWh. A shutdown nobody confirmed
 * (skipped, failed, offline) saves nothing. The watts are your own assumption, so are the price and the currency label.
 */
final class PowerEnergyEstimator
{
    public const CAP_HOURS = 24;

    public function __construct(private readonly PowerSettings $settings, private readonly PowerTargets $targets)
    {
    }

    /**
     * @return array{days:int,pc_hours:float,kwh:float,cost:?float,currency:string,watts:int,price:?float,shutdowns:int}
     */
    public function lastDays(int $days = 30, ?CarbonInterface $now = null): array
    {
        if ($now !== null) {
            return $this->compute($days, $now);
        }

        return Cache::remember(self::cacheKey($days), 300, fn () => $this->compute($days, null));
    }

    /** Drops the cached estimate (a run changed). */
    public function forget(): void
    {
        foreach ([7, 30, 90] as $d) {
            Cache::forget(self::cacheKey($d));
        }
    }

    private static function cacheKey(int $days): string
    {
        return 'power.energy.'.(Tenancy::currentId() ?? 'platform').'.'.$days;
    }

    /** @return array{days:int,pc_hours:float,kwh:float,cost:?float,currency:string,watts:int,price:?float,shutdowns:int} */
    private function compute(int $days, ?CarbonInterface $now): array
    {
        $now = CarbonImmutable::instance($now ?? now())->utc();
        $schedules = PowerSchedule::query()->get()->keyBy('id');
        $covering = []; // device id => list<PowerSchedule>
        foreach ($schedules as $s) {
            if (! $s->enabled || $s->wake_at === null) {
                continue;
            }
            foreach ($this->targets->deviceIds($s) as $id) {
                $covering[$id][] = $s;
            }
        }

        $hours = 0.0;
        $shutdowns = 0;
        foreach (PowerScheduleRun::query()->where('action', 'shutdown')->where('scheduled_for', '>=', $now->subDays($days))->get() as $run) {
            foreach ($run->entries() as $deviceId => $e) {
                if (($e['outcome'] ?? '') !== PowerScheduleRunner::CONFIRMED || empty($e['down_at'])) {
                    continue;
                }
                $h = self::hoursOff(CarbonImmutable::parse($e['down_at']), empty($e['back_online_at']) ? null : CarbonImmutable::parse($e['back_online_at']), $covering[$deviceId] ?? [], $now);
                if ($h > 0) {
                    $hours += $h;
                    $shutdowns++;
                }
            }
        }

        $watts = $this->settings->wattsPerPc();
        $price = $this->settings->pricePerKwh();
        $kwh = $hours * $watts / 1000;

        return [
            'days' => $days, 'pc_hours' => round($hours, 1), 'kwh' => round($kwh, 1), 'cost' => $price !== null ? round($kwh * $price, 2) : null,
            'currency' => $this->settings->currency(), 'watts' => $watts, 'price' => $price, 'shutdowns' => $shutdowns,
        ];
    }

    /**
     * Hours one PC was off for one confirmed shutdown.
     *
     * @param  list<PowerSchedule>  $coveringSchedules  enabled schedules with a wake time that cover the PC
     */
    public static function hoursOff(CarbonImmutable $downAt, ?CarbonImmutable $backOnlineAt, array $coveringSchedules, CarbonInterface $now): float
    {
        $end = $downAt->addHours(self::CAP_HOURS);
        foreach ($coveringSchedules as $s) {
            $wake = PowerScheduleTimes::next($s, 'wake', $downAt);
            if ($wake !== null && $wake->lt($end)) {
                $end = $wake;
            }
        }
        if ($backOnlineAt !== null && $backOnlineAt->lt($end)) {
            $end = $backOnlineAt;
        }
        $now = CarbonImmutable::instance($now);
        if ($end->gt($now)) {
            $end = $now; // only the time that has really passed
        }

        return max(0.0, $downAt->diffInSeconds($end, false) / 3600);
    }
}
