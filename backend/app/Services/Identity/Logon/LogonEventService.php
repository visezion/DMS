<?php

namespace App\Services\Identity\Logon;

use App\Models\Device;
use App\Models\Identity\IdentityLogonEvent;
use App\Models\Identity\IdentityLogonService;
use App\Support\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

/**
 * Sign-in events reported by the service: idempotent ingestion, the numbers of the Authentication Activity page, and retention.
 * Events carry no secrets. The username is personal data, so rows are deleted after the retention period.
 */
class LogonEventService
{
    public const MAX_BATCH = 500;

    /** Results that count as a successful sign-in (tile verdict "ok" and the bridge's own aligned/in-sync statuses). */
    public const SUCCESS_RESULTS = ['ok', 'in_sync', 'aligned', 'changed'];

    public const WINDOWS = ['1h' => 1, '24h' => 24, '7d' => 168, '30d' => 720];

    /** A key anywhere in a payload that looks like it carries a password or secret: the whole request is refused. */
    public static function containsSecretKey(mixed $data): bool
    {
        if (! is_array($data)) {
            return false;
        }
        foreach ($data as $key => $value) {
            if (is_string($key) && LogonSettings::looksSecret($key)) {
                return true;
            }
            if (self::containsSecretKey($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string,mixed>>  $events  already validated
     * @return array{accepted:int,duplicates:int}
     */
    public function ingest(IdentityLogonService $bridge, array $events): array
    {
        $ids = array_values(array_unique(array_map(fn ($e) => (string) $e['request_id'], $events)));
        $existing = IdentityLogonEvent::query()->where('service_id', $bridge->id)->whereIn('request_id', $ids)->pluck('request_id')->flip()->all();

        $deviceIds = array_values(array_unique(array_filter(array_map(fn ($e) => $e['device_id'] ?? null, $events), fn ($id) => is_string($id) && Str::isUuid($id))));
        $knownDevices = $deviceIds === [] ? [] : Device::query()->whereIn('id', $deviceIds)->pluck('id')->flip()->all();

        $accepted = 0;
        $duplicates = 0;
        foreach ($events as $e) {
            $rid = (string) $e['request_id'];
            if (isset($existing[$rid])) {
                $duplicates++;
                continue;
            }
            $existing[$rid] = true;
            $deviceId = isset($e['device_id']) && isset($knownDevices[$e['device_id']]) ? $e['device_id'] : null;
            try {
                IdentityLogonEvent::query()->create([
                    'service_id' => $bridge->id, 'request_id' => $rid, 'at' => $e['at'],
                    'username' => mb_substr((string) $e['username'], 0, 190), 'computer' => isset($e['computer']) ? mb_substr((string) $e['computer'], 0, 190) : null,
                    'device_id' => $deviceId, 'op' => (string) $e['op'], 'result' => (string) $e['result'],
                    'reason' => isset($e['reason']) ? mb_substr((string) $e['reason'], 0, 255) : null,
                    'latency_ms' => isset($e['latency_ms']) ? (int) $e['latency_ms'] : null,
                    'timings' => isset($e['timings_ms']) && is_array($e['timings_ms']) ? $this->numeric($e['timings_ms']) : null,
                ]);
                $accepted++;
            } catch (QueryException $ex) {
                // a parallel request stored the same (service, request id) first: that is exactly a duplicate
                if (! IdentityLogonEvent::query()->where('service_id', $bridge->id)->where('request_id', $rid)->exists()) {
                    throw $ex;
                }
                $duplicates++;
            }
        }

        return ['accepted' => $accepted, 'duplicates' => $duplicates];
    }

    /** @return array<string,int> */
    private function numeric(array $timings): array
    {
        $out = [];
        foreach ($timings as $k => $v) {
            if (is_string($k) && is_numeric($v)) {
                $out[mb_substr($k, 0, 40)] = (int) $v;
            }
        }

        return $out;
    }

    /**
     * @param  array<string,mixed>  $filters  window (1h|24h|7d|30d), from, to, result (success|failed|<exact result>), user, computer
     * @return array{0:CarbonImmutable,1:CarbonImmutable}
     */
    public function range(array $filters): array
    {
        $to = $this->date($filters['to'] ?? null) ?? CarbonImmutable::now();
        $from = $this->date($filters['from'] ?? null);
        if ($from === null) {
            $hours = self::WINDOWS[(string) ($filters['window'] ?? '24h')] ?? 24;
            $from = $to->subHours($hours);
        }
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        return [$from, $to];
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string,mixed> $filters */
    public function query(array $filters): Builder
    {
        [$from, $to] = $this->range($filters);
        $q = IdentityLogonEvent::query()->where('at', '>=', $from)->where('at', '<=', $to);
        $result = (string) ($filters['result'] ?? '');
        if ($result === 'success') {
            $q->whereIn('result', self::SUCCESS_RESULTS);
        } elseif ($result === 'failed') {
            $q->whereNotIn('result', self::SUCCESS_RESULTS);
        } elseif ($result !== '') {
            $q->where('result', $result);
        }
        foreach (['user' => 'username', 'computer' => 'computer'] as $key => $column) {
            $value = trim((string) ($filters[$key] ?? ''));
            if ($value !== '') {
                $q->where($column, 'like', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value).'%');
            }
        }

        return $q;
    }

    /**
     * KPI numbers and the bucketed series (hourly up to two days, daily beyond) for the same filters as the table.
     *
     * @param  array<string,mixed>  $filters
     * @return array{successful:int,failed:int,total:int,avg_latency_ms:?int,p95_latency_ms:?int,series:list<array{label:string,ok:int,failed:int}>,hourly:bool}
     */
    public function stats(array $filters): array
    {
        [$from, $to] = $this->range($filters);
        $rows = $this->query($filters)->orderBy('at')->limit(200000)->get(['at', 'result', 'latency_ms']);

        $hourly = $from->diffInHours($to) <= 48;
        $series = [];
        $cursor = $hourly ? $from->startOfHour() : $from->startOfDay();
        $step = $hourly ? '1 hour' : '1 day';
        $format = $hourly ? 'M j H:00' : 'M j';
        $guard = 0;
        while ($cursor->lte($to) && $guard++ < 800) {
            $series[$cursor->format($hourly ? 'Y-m-d H' : 'Y-m-d')] =['label' => $cursor->format($format), 'ok' => 0, 'failed' => 0];
            $cursor = $cursor->modify('+'.$step);
        }

        $ok = 0;
        $failed = 0;
        $latencies = [];
        foreach ($rows as $row) {
            $success = in_array($row->result, self::SUCCESS_RESULTS, true);
            $success ? $ok++ : $failed++;
            if ($row->latency_ms !== null) {
                $latencies[] = (int) $row->latency_ms;
            }
            $key = $row->at->format($hourly ? 'Y-m-d H' : 'Y-m-d');
            if (isset($series[$key])) {
                $series[$key][$success ? 'ok' : 'failed']++;
            }
        }
        sort($latencies);
        $n = count($latencies);

        return [
            'successful' => $ok, 'failed' => $failed, 'total' => $ok + $failed,
            'avg_latency_ms' => $n ? (int) round(array_sum($latencies) / $n) : null,
            'p95_latency_ms' => $n ? $latencies[max(0, (int) ceil(0.95 * $n) - 1)] : null,
            'series' => array_values($series), 'hourly' => $hourly,
        ];
    }

    /** Deletes events older than the retention of each organisation (or $days when given). @return int rows deleted */
    public function prune(?int $days = null): int
    {
        $deleted = 0;
        Tenancy::eachTenant(function () use ($days, &$deleted): void {
            $keep = $days ?? app(LogonSettings::class)->retentionDays();
            $deleted += IdentityLogonEvent::query()->where('at', '<', now()->subDays(max(1, $keep)))->delete();
        });

        return $deleted;
    }
}
