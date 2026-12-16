<?php

namespace App\Services\AgentSecurity;

use App\Models\Device;
use App\Models\DeviceSecurityEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Ingests the `agent_security` field of a check-in (agent: ApiClient.BuildAgentSecurityReport), keeps a bounded snapshot
 * in devices.tags['agent_security'] and the events in device_security_events, and raises server-side events:
 *   trust_not_pinned   the agent's keyset trust status changed to something other than `pinned`
 *   checkin_missed / checkin_missed_24h   (dms:agent-security:check-missed) - the tamper-detection counterpart of the service ACL
 *   checkin_recovered  the device reported again after a missed-check-in event
 * Alerts are the events with severity warning or critical.
 */
class AgentSecurityService
{
    public const TRUST_STATUSES = ['pinned', 'pinned_tofu', 'legacy_unsigned', 'not_provisioned', 'rejected'];

    /** @var array<string,string> exact kinds to severity */
    private const SEVERITY = [
        'keyset_refused' => 'critical',
        'transport_refused' => 'warning',
        'insecure_transport_override' => 'warning',
        'download_refused' => 'warning',
        'agent_gap' => 'warning',
        'trust_root_pinned_tofu' => 'warning',
        'trust_provisioned_root_ignored' => 'warning',
        'keyset_legacy_unsigned' => 'warning',
        'trust_not_pinned' => 'warning',
        'checkin_missed' => 'warning',
        'checkin_missed_24h' => 'critical',
        'agent_update_failed' => 'warning',
        'agent_update_rollback' => 'warning',
    ];

    public static function severityFor(string $kind): string
    {
        if (isset(self::SEVERITY[$kind])) {
            return self::SEVERITY[$kind];
        }
        if (str_starts_with($kind, 'integrity')) {
            return 'critical';
        }
        if (str_starts_with($kind, 'agent_update') && (str_contains($kind, 'fail') || str_contains($kind, 'rollback'))) {
            return 'warning';
        }

        return 'info';
    }

    /**
     * Returns the tags with the snapshot merged in. Never throws on malformed input (it is dropped).
     *
     * @param  array<string,mixed>  $tags
     * @param  mixed  $report  the raw agent_security value
     * @return array<string,mixed>
     */
    public function ingest(Device $device, array $tags, mixed $report): array
    {
        if (! is_array($report)) {
            return $tags;
        }

        $trust = $this->str($report['trust_status'] ?? null, 24);
        $previous = is_array($tags['agent_security'] ?? null) ? $tags['agent_security'] : [];
        $snapshot = [
            'transport' => $this->str($report['transport'] ?? null, 64),
            'trust_status' => in_array($trust, self::TRUST_STATUSES, true) ? $trust : 'unknown',
            'trust_root_kids' => array_slice(array_values(array_filter(array_map(fn ($v) => $this->str($v, 64), (array) ($report['trust_root_kids'] ?? [])))), 0, 5),
            'trust_pin_source' => $this->str($report['trust_pin_source'] ?? null, 32),
            'device_key_storage' => $this->str($report['device_key_storage'] ?? null, 32),
            'policy_version' => is_numeric($report['policy_version'] ?? null) ? (int) $report['policy_version'] : null,
            'run_command_enabled' => (bool) ($report['run_command_enabled'] ?? false),
            'reported_at' => now()->toIso8601String(),
        ];
        $tags['agent_security'] = $snapshot;

        // DMS code signing: which DMS certificates this PC trusts and who signed its agent; queues the trust job when it is out of step.
        $codeSigning = app(\App\Services\Trust\CodeSigningTrustDispatcher::class)->ingest($device, $report['code_signing'] ?? null);
        if ($codeSigning !== null) {
            $tags['code_signing'] = $codeSigning;
        }

        $limit = max(1, (int) config('dms.agent_security.events_per_checkin', 50));
        $events = array_slice(array_values(array_filter((array) ($report['events'] ?? []), 'is_array')), 0, $limit);
        foreach ($events as $event) {
            $this->recordEvent($device, (string) ($event['kind'] ?? ''), $this->str($event['detail'] ?? null, 500), $this->parseTime($event['at'] ?? null), 'agent');
        }

        // Derived alert: trust left the pinned state (once per change, not on every check-in).
        $status = $snapshot['trust_status'];
        if ($status !== 'pinned' && $status !== ($previous['trust_status'] ?? null)) {
            $this->recordEvent($device, 'trust_not_pinned', 'Keyset trust status is '.$status.' (transport '.($snapshot['transport'] ?? '?').').', now(), 'server', $status === 'rejected' ? 'critical' : null);
        }

        $this->pruneDevice($device->id);

        return $tags;
    }

    /**
     * Records a recovery event when the device reports again after a missed-check-in alert.
     */
    public function onCheckin(Device $device, ?CarbonInterface $previousSeenAt): void
    {
        $minutes = max(1, (int) config('dms.agent_security.missed_checkin_min_minutes', 15));
        if ($previousSeenAt === null || $previousSeenAt->gt(now()->subMinutes($minutes))) {
            return;
        }
        $open = DeviceSecurityEvent::query()->withoutGlobalScopes()
            ->where('device_id', $device->id)
            ->whereIn('kind', ['checkin_missed', 'checkin_missed_24h'])
            ->where('occurred_at', '>=', $previousSeenAt)
            ->exists();
        if ($open) {
            $this->recordEvent($device, 'checkin_recovered', 'Device checked in again after '.$previousSeenAt->diffForHumans(now(), true).' of silence.', now(), 'server');
        }
    }

    public function recordEvent(Device $device, string $kind, ?string $detail, ?CarbonInterface $at, string $source, ?string $severity = null): ?DeviceSecurityEvent
    {
        $kind = strtolower(trim($kind));
        if ($kind === '' || preg_match('/^[a-z0-9_.-]{1,64}$/', $kind) !== 1) {
            return null;
        }
        $at = $at ?? now();
        $fingerprint = hash('sha256', $kind."\n".$at->copy()->utc()->format('Y-m-d\TH:i:s.u')."\n".$detail);

        $exists = DeviceSecurityEvent::query()->withoutGlobalScopes()->where('device_id', $device->id)->where('fingerprint', $fingerprint)->exists();
        if ($exists) {
            return null; // the agent repeats events until a check-in succeeded
        }

        return DeviceSecurityEvent::query()->withoutGlobalScopes()->create([
            'tenant_id' => $device->tenant_id,
            'device_id' => $device->id,
            'kind' => $kind,
            'severity' => $severity ?? self::severityFor($kind),
            'source' => $source,
            'detail' => $detail,
            'fingerprint' => $fingerprint,
            'occurred_at' => $at,
            'reported_at' => now(),
        ]);
    }

    /**
     * Raises checkin_missed / checkin_missed_24h for devices that stopped reporting. Stateless: an outage is "open" when an event
     * newer than last_seen_at exists. Devices silent for more than $ignoreAfterDays are treated as retired and left alone.
     *
     * @return array{raised:int,checked:int}
     */
    public function raiseMissedCheckins(int $ignoreAfterDays = 30): array
    {
        $intervalSeconds = max(15, (int) config('services.endpoint_intelligence.checkin_interval_seconds', 60));
        $threshold = max(
            max(1, (int) config('dms.agent_security.missed_checkin_min_minutes', 15)),
            (int) ceil(max(1, (int) config('dms.agent_security.missed_checkin_intervals', 10)) * $intervalSeconds / 60)
        );

        $raised = 0;
        $checked = 0;
        Device::query()->withoutGlobalScopes()
            ->whereNotNull('last_seen_at')
            ->where('last_seen_at', '<=', now()->subMinutes($threshold))
            ->where('last_seen_at', '>=', now()->subDays($ignoreAfterDays))
            ->orderBy('id')
            ->chunkById(200, function ($devices) use (&$raised, &$checked, $threshold): void {
                foreach ($devices as $device) {
                    $checked++;
                    $seen = $device->last_seen_at;
                    $events = DeviceSecurityEvent::query()->withoutGlobalScopes()
                        ->where('device_id', $device->id)->whereIn('kind', ['checkin_missed', 'checkin_missed_24h'])
                        ->where('occurred_at', '>=', $seen)->pluck('kind')->all();
                    $silentMinutes = (int) $seen->diffInMinutes(now());
                    if ($silentMinutes >= 1440 && ! in_array('checkin_missed_24h', $events, true)) {
                        $this->recordEvent($device, 'checkin_missed_24h', "No check-in for {$silentMinutes} minutes (last seen {$seen->toIso8601String()}).", now(), 'server');
                        $raised++;
                    }
                    if (! in_array('checkin_missed', $events, true)) {
                        $this->recordEvent($device, 'checkin_missed', "No check-in for {$silentMinutes} minutes (threshold {$threshold}; last seen {$seen->toIso8601String()}).", now(), 'server');
                        $raised++;
                    }
                }
            });

        return ['raised' => $raised, 'checked' => $checked];
    }

    /**
     * Retention: events older than N days, and anything beyond the per-device cap (newest kept).
     */
    public function prune(?int $days = null): int
    {
        $days = $days ?? max(1, (int) config('dms.agent_security.event_retention_days', 180));
        $deleted = DeviceSecurityEvent::query()->withoutGlobalScopes()->where('occurred_at', '<', now()->subDays($days))->delete();

        $cap = max(10, (int) config('dms.agent_security.events_per_device_max', 500));
        $over = DeviceSecurityEvent::query()->withoutGlobalScopes()
            ->selectRaw('device_id, count(*) as c')->groupBy('device_id')->havingRaw('count(*) > ?', [$cap])->pluck('c', 'device_id');
        foreach ($over as $deviceId => $count) {
            $deleted += $this->trimDevice((string) $deviceId, $cap);
        }

        return (int) $deleted;
    }

    private function pruneDevice(string $deviceId): void
    {
        $cap = max(10, (int) config('dms.agent_security.events_per_device_max', 500));
        if (DeviceSecurityEvent::query()->withoutGlobalScopes()->where('device_id', $deviceId)->count() > $cap) {
            $this->trimDevice($deviceId, $cap);
        }
    }

    private function trimDevice(string $deviceId, int $cap): int
    {
        $keepIds = DeviceSecurityEvent::query()->withoutGlobalScopes()->where('device_id', $deviceId)
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit($cap)->pluck('id')->all();

        return DeviceSecurityEvent::query()->withoutGlobalScopes()->where('device_id', $deviceId)->whereNotIn('id', $keepIds)->delete();
    }

    private function str(mixed $value, int $max): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $value));

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    private function parseTime(mixed $value): ?CarbonInterface
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            $time = Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }

        // Clock-skew guard: an event may not be dated in the future or absurdly far in the past.
        return $time->isFuture() ? now() : ($time->lt(now()->subYear()) ? now()->subYear() : $time);
    }
}
