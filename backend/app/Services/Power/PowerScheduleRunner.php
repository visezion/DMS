<?php

namespace App\Services\Power;

use App\Exceptions\ProtectionException;
use App\Models\Device;
use App\Models\Power\PowerReadiness;
use App\Models\Power\PowerSchedule;
use App\Models\Power\PowerScheduleRun;
use App\Models\ProtectionCommand;
use App\Services\AuditLogger;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\ProtectionActionCatalog;
use App\Services\Protection\ProtectionCommandService;
use App\Services\Protection\ProtectionSettings;
use App\Services\Protection\ProtectionStatus;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

/**
 * Carries out one wake or shutdown of a schedule and keeps the per-PC outcome up to date.
 *
 * Shutdown: every target PC that is online and not busy gets a normal `power` command (origin system, so it goes through the same
 * approval, audit and delivery path as every other command) with only_if_no_users = the schedule's "skip if signed in" choice and a
 * delay of the warning minutes. Wake: every offline target PC gets a normal `wake_on_lan` command, relayed by an online PC on its subnet.
 * Outcome per PC: sent / confirmed / woke / did_not_wake / skipped_signed_in / skipped_busy / kept_on_relay / offline / already_on / failed.
 *
 * Wake-on-LAN only. One relay per network segment: when a shutdown would turn off every DMS PC that is online in a segment, one target PC stays on
 * (kept_on_relay) to send the wake-up packets. After a wake, a PC that checks in has woke (and Wake-on-LAN is verified for it); one that does not
 * within 30 minutes did_not_wake.
 */
final class PowerScheduleRunner
{
    /** Delay of a shutdown that spares signed-in people: they are checked on arrival, so the gap after the check stays short. */
    public const PROTECTED_DELAY_SECONDS = 60;

    public const SENT = 'sent';
    public const CONFIRMED = 'confirmed';
    public const SKIPPED_SIGNED_IN = 'skipped_signed_in';
    public const SKIPPED_BUSY = 'skipped_busy';
    public const OFFLINE = 'offline';
    public const ALREADY_ON = 'already_on';
    public const FAILED = 'failed';
    public const KEPT_ON_RELAY = 'kept_on_relay';
    public const WOKE = 'woke';
    public const DID_NOT_WAKE = 'did_not_wake';

    /** A PC that has not checked in this long after the wake time did not wake up. */
    public const WAKE_PROOF_MINUTES = 30;

    /** A PC that checks in this long after its shutdown was due did not shut down (or was started again). */
    public const BACK_ONLINE_GRACE_SECONDS = 180;

    public function __construct(
        private readonly ProtectionCommandService $commands,
        private readonly ProtectionSettings $protection,
        private readonly PowerTargets $targets,
        private readonly PowerBusy $busy,
        private readonly PowerRelayPlanner $relays,
        private readonly AuditLogger $audit,
    ) {
    }

    /** @return list<array{schedule:string,action:string,run:string}> runs started by this tick (due actions of every enabled schedule) */
    public function tick(?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now())->utc();
        $started = [];
        foreach (PowerSchedule::query()->where('enabled', true)->get() as $schedule) {
            foreach (PowerScheduleTimes::due($schedule, $now) as $due) {
                try {
                    $run = $this->start($schedule, $due['action'], $due['at'], 'schedule', null, $now);
                } catch (\Throwable $e) {
                    report($e);
                    $this->recordFailure($schedule, $due['action'], $due['at'], $e);

                    continue;
                }
                if ($run !== null) {
                    $started[] = ['schedule' => (string) $schedule->id, 'action' => $due['action'], 'run' => (string) $run->id];
                }
            }
        }
        $this->refreshRecent($now);

        return $started;
    }

    /** Marks the run of a due action as failed (creating it when start() died before it existed) so the detail page shows why. */
    private function recordFailure(PowerSchedule $schedule, string $action, CarbonInterface $at, \Throwable $e): void
    {
        try {
            $reason = Str::limit(trim(preg_replace('/\s+/', ' ', $e->getMessage()) ?? '') ?: class_basename($e), 250, '');
            $run = PowerScheduleRun::query()->firstOrCreate(
                ['schedule_id' => $schedule->id, 'action' => $action, 'scheduled_for' => CarbonImmutable::instance($at)->utc()],
                ['id' => (string) Str::uuid(), 'trigger' => 'schedule', 'details' => []],
            );
            $run->forceFill(['error' => $reason])->save();
        } catch (\Throwable $inner) {
            report($inner);
        }
    }

    /**
     * Starts one run. Returns null when this schedule already ran this action at this instant (the unique key makes a second tick harmless).
     */
    public function start(PowerSchedule $schedule, string $action, CarbonInterface $scheduledFor, string $trigger, ?int $userId, ?CarbonInterface $now = null): ?PowerScheduleRun
    {
        $now = CarbonImmutable::instance($now ?? now())->utc();
        if (PowerScheduleRun::query()->where('schedule_id', $schedule->id)->where('action', $action)->where('scheduled_for', CarbonImmutable::instance($scheduledFor)->utc())->exists()) {
            return null;
        }
        try {
            $run = PowerScheduleRun::query()->create([
                'id' => (string) Str::uuid(), 'schedule_id' => $schedule->id, 'action' => $action, 'trigger' => $trigger,
                'scheduled_for' => CarbonImmutable::instance($scheduledFor)->utc(), 'created_by' => $userId, 'details' => [],
            ]);
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                return null;
            }
            throw $e;
        }

        $entries = $action === 'shutdown' ? $this->shutdown($schedule, $run, $now, $userId) : $this->wake($schedule, $run, $now, $userId);
        $run->forceFill(['details' => $entries])->save();
        $this->recount($run);
        $this->refresh($run, $now);
        app(PowerEnergyEstimator::class)->forget();
        $this->audit->log('power.run.'.$action, 'power_schedule', (string) $schedule->id, null, [
            'trigger' => $trigger, 'run_id' => $run->id, 'sent' => $run->sent, 'skipped_signed_in' => $run->skipped_signed_in, 'skipped_busy' => $run->skipped_busy,
            'offline' => $run->offline, 'already_on' => $run->already_on, 'failed' => $run->failed,
        ], $userId);

        return $run->refresh();
    }

    /** @return array<string,array<string,mixed>> */
    private function shutdown(PowerSchedule $schedule, PowerScheduleRun $run, CarbonImmutable $now, ?int $userId): array
    {
        $devices = $this->devices($this->targets->deviceIds($schedule));
        $offlineAfter = $this->protection->offlineAfterMinutes();
        $entries = [];
        $candidates = [];
        foreach ($devices as $d) {
            if (ProtectionStatus::isOffline($d->last_seen_at, $offlineAfter, $now)) {
                $entries[$d->id] = $this->entry($d, self::OFFLINE, 'The PC is already off or not reachable.');
            } else {
                $candidates[] = (string) $d->id;
            }
        }
        $busy = $this->busy->reasons($candidates, $now);
        $send = [];
        foreach ($candidates as $id) {
            if (isset($busy[$id])) {
                $entries[$id] = $this->entry($devices[$id], self::SKIPPED_BUSY, $busy[$id]);
            } else {
                $send[] = $id;
            }
        }

        // One relay per network segment: when this shutdown would leave a segment with no PC on, one PC of it stays on to send the wake-up packets.
        if ($schedule->keep_relay && $send !== []) {
            $keep = $this->relays->choose(array_intersect_key($devices, array_flip($send)), $now, $devices);
            foreach ($keep as $id => $segment) {
                $entries[$id] = $this->entry($devices[$id], self::KEPT_ON_RELAY, 'Kept on to send the wake-up signal to the other PCs of its network.') + ['segment' => $segment];
            }
            $send = array_values(array_diff($send, array_keys($keep)));
        }

        // The agent checks "only if nobody is signed in" when the command arrives, not when the delay ends. With that protection on, a
        // long warning would only widen the gap in which someone can sign in and still lose their work (nobody is there to read it
        // anyway), so the PC shuts down one minute after the check. The warning minutes apply when signed-in people are shut down too.
        $delay = $schedule->skip_if_signed_in ? self::PROTECTED_DELAY_SECONDS : max(0, min(30, (int) $schedule->warn_minutes)) * 60;
        if ($send !== []) {
            $this->submit($schedule, $run, $send, $devices, $entries, [
                'action' => 'shutdown', 'delay_seconds' => $delay, 'message' => self::message($schedule),
                'only_if_no_users' => (bool) $schedule->skip_if_signed_in, 'force' => false,
            ], ProtectionActionCatalog::POWER, $userId, 'Power schedule: shut down ('.$schedule->name.')', $delay);
        }

        return $entries;
    }

    /** @return array<string,array<string,mixed>> */
    private function wake(PowerSchedule $schedule, PowerScheduleRun $run, CarbonImmutable $now, ?int $userId): array
    {
        $this->refreshRecent($now); // a shutdown confirmed a moment ago must be known before we decide who is off
        $devices = $this->devices($this->targets->deviceIds($schedule));
        $offlineAfter = $this->protection->offlineAfterMinutes();
        $confirmedOff = $this->confirmedOff(array_keys($devices), $now);
        $entries = [];
        $send = [];
        $knownOff = [];
        foreach ($devices as $d) {
            $id = (string) $d->id;
            if (ProtectionStatus::isOffline($d->last_seen_at, $offlineAfter)) {
                $send[] = $id;
            } elseif (isset($confirmedOff[$id])) {
                // The last check-in was inside the offline threshold, but DMS confirmed the PC's shutdown after it: the PC is off.
                $knownOff[] = $id;
            } else {
                $entries[$id] = $this->entry($d, self::ALREADY_ON, 'The PC is already on.');
            }
        }
        if ($send !== []) {
            $this->submit($schedule, $run, $send, $devices, $entries, [], ProtectionActionCatalog::WAKE_ON_LAN, $userId, 'Power schedule: wake ('.$schedule->name.')', 0);
        }
        if ($knownOff !== []) {
            $this->submit($schedule, $run, $knownOff, $devices, $entries, ['known_off' => true], ProtectionActionCatalog::WAKE_ON_LAN, $userId, 'Power schedule: wake ('.$schedule->name.')', 0, ':off');
        }
        foreach ($entries as $id => $e) {
            if (isset($e['command_id'])) {
                $entries[$id]['method'] = 'wol';
            }
        }

        return $entries;
    }

    /**
     * PCs whose shutdown DMS confirmed (a power schedule's shutdown command succeeded) at or after their last check-in: they are off, however recently
     * they checked in. A check-in after the shutdown time means the PC was started again.
     *
     * @param  list<string>  $deviceIds
     * @return array<string,CarbonImmutable> device id => the confirmed shutdown time
     */
    public function confirmedOff(array $deviceIds, CarbonImmutable $now): array
    {
        $down = [];
        $wanted = array_flip($deviceIds);
        foreach (PowerScheduleRun::query()->where('action', 'shutdown')->where('scheduled_for', '>=', $now->subDays(3))->get() as $r) {
            foreach ($r->entries() as $id => $e) {
                if (! isset($wanted[$id]) || ($e['outcome'] ?? '') !== self::CONFIRMED || empty($e['down_at'])) {
                    continue;
                }
                $at = CarbonImmutable::parse($e['down_at'])->utc();
                if ($at->lte($now) && (! isset($down[$id]) || $at->gt($down[$id]))) {
                    $down[$id] = $at;
                }
            }
        }
        if ($down === []) {
            return [];
        }
        $seen = Device::query()->whereIn('id', array_keys($down))->pluck('last_seen_at', 'id');
        $off = [];
        foreach ($down as $id => $at) {
            $last = $seen->get($id);
            if ($last === null || $at->gte(CarbonImmutable::instance($last))) {
                $off[$id] = $at;
            }
        }

        return $off;
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string,Device>  $devices
     * @param  array<string,array<string,mixed>>  $entries
     * @param  array<string,mixed>  $params
     */
    private function submit(PowerSchedule $schedule, PowerScheduleRun $run, array $ids, array $devices, array &$entries, array $params, string $action, ?int $userId, string $reason, int $delay, string $keySuffix = ''): void
    {
        try {
            $result = $this->commands->submit(new CommandSubmission(
                $action, $params, deviceIds: $ids, reason: $reason, origin: $userId === null ? 'system' : 'human', requestedBy: $userId,
                idempotencyKey: 'power:'.$run->id.$keySuffix, expiresInMinutes: $action === ProtectionActionCatalog::POWER ? max(5, intdiv($delay, 60) + 5) : 60,
            ));
        } catch (ProtectionException $e) {
            foreach ($ids as $id) {
                $entries[$id] = $this->entry($devices[$id], self::FAILED, $e->getMessage());
            }

            return;
        }
        $handled = [];
        foreach ($result->commands as $command) {
            $handled[$command->device_id] = true;
            $entries[$command->device_id] = $this->entry($devices[$command->device_id] ?? Device::query()->find($command->device_id), self::SENT, 'Waiting for the PC to pick up the command.')
                + ['command_id' => (string) $command->id, 'delay_seconds' => $delay];
        }
        foreach ($result->skipped as $skip) {
            $handled[$skip['device_id']] = true;
            $entries[$skip['device_id']] = $this->entry($devices[$skip['device_id']] ?? null, self::FAILED, self::plain($skip['code'], $skip['reason']));
        }
        foreach ($ids as $id) {
            if (! isset($handled[$id])) {
                $entries[$id] = $this->entry($devices[$id], self::FAILED, 'The command was not created.');
            }
        }
    }

    /** Brings the sent entries of runs of the last 24 hours up to date from their commands and check-ins. */
    public function refreshRecent(CarbonImmutable $now): void
    {
        $open = [self::SENT, self::CONFIRMED];
        foreach (PowerScheduleRun::query()->where('scheduled_for', '>=', $now->subDay())->get() as $run) {
            // Only runs with a PC still to follow (command open, or a confirmed shutdown whose PC may come back) need a look.
            $needs = false;
            foreach ($run->entries() as $e) {
                if (in_array($e['outcome'] ?? '', $open, true)) {
                    $needs = true;
                    break;
                }
            }
            if ($needs) {
                $this->refresh($run, $now);
            }
        }
    }

    public function refresh(PowerScheduleRun $run, ?CarbonInterface $now = null): void
    {
        $now = CarbonImmutable::instance($now ?? now())->utc();
        $entries = $run->entries();
        $changed = false;
        $commandIds = array_values(array_filter(array_map(fn ($e) => $e['command_id'] ?? null, $entries)));
        $commands = $commandIds === [] ? collect() : ProtectionCommand::query()->whereIn('id', $commandIds)->get()->keyBy('id');
        $deviceIds = array_keys(array_filter($entries, fn ($e) => ($e['outcome'] ?? '') === self::CONFIRMED && ($run->action === 'wake' || empty($e['back_online_at']))));
        $seen = $deviceIds === [] ? collect() : Device::query()->whereIn('id', $deviceIds)->pluck('last_seen_at', 'id');

        foreach ($entries as $deviceId => $e) {
            $outcome = (string) ($e['outcome'] ?? '');
            if ($outcome === self::SENT && ($command = $commands->get($e['command_id'] ?? '')) instanceof ProtectionCommand) {
                $new = $this->fromCommand($run->action, $command, $e);
                if ($new !== null) {
                    $entries[$deviceId] = $new;
                    $changed = true;
                }
            } elseif ($outcome === self::CONFIRMED && $run->action === 'wake') {
                $proof = $this->wakeProof($run, $e, $seen->get($deviceId), $now);
                if ($proof !== null) {
                    $entries[$deviceId] = $proof;
                    $changed = true;
                    $this->recordProof((string) $deviceId, $proof);
                }
            } elseif ($outcome === self::CONFIRMED && $run->action === 'shutdown' && empty($e['back_online_at']) && ! empty($e['down_at'])) {
                $down = CarbonImmutable::parse($e['down_at']);
                $last = $seen->get($deviceId);
                if ($last !== null && CarbonImmutable::instance($last)->gt($down->addSeconds(self::BACK_ONLINE_GRACE_SECONDS))) {
                    $entries[$deviceId]['back_online_at'] = CarbonImmutable::instance($last)->utc()->min($now)->toIso8601String();
                    $changed = true;
                }
            }
        }
        if ($changed) {
            $run->forceFill(['details' => $entries])->save();
            $this->recount($run);
            app(PowerEnergyEstimator::class)->forget();
        }
    }

    /**
     * Proof of a wake: a PC that checks in after the wake-up signal was sent has woke; one that has not checked in 30 minutes after the wake time
     * did_not_wake. Null while it is still too early to tell.
     *
     * @param  array<string,mixed>  $entry
     * @return array<string,mixed>|null
     */
    private function wakeProof(PowerScheduleRun $run, array $entry, mixed $lastSeen, CarbonImmutable $now): ?array
    {
        $sentAt = ! empty($entry['confirmed_at']) ? CarbonImmutable::parse($entry['confirmed_at'])->utc() : CarbonImmutable::instance($run->scheduled_for)->utc();
        $from = $sentAt->max(CarbonImmutable::instance($run->scheduled_for)->utc());
        if ($lastSeen !== null && CarbonImmutable::instance($lastSeen)->gt($from)) {
            $entry['outcome'] = self::WOKE;
            $entry['woke_at'] = CarbonImmutable::instance($lastSeen)->utc()->toIso8601String();
            $entry['reason'] = 'The PC woke up and checked in.';

            return $entry;
        }
        if (CarbonImmutable::instance($run->scheduled_for)->utc()->addMinutes(self::WAKE_PROOF_MINUTES)->lte($now)) {
            $entry['outcome'] = self::DID_NOT_WAKE;
            $entry['reason'] = 'The PC did not wake up. Check the BIOS Wake-on-LAN setting, the network card setting, or whether a relay PC was on in that network.';

            return $entry;
        }

        return null;
    }

    /** Keeps the readiness row of the PC up to date with what really happened (Wake-on-LAN counts as verified only after a real wake). */
    private function recordProof(string $deviceId, array $entry): void
    {
        $woke = ($entry['outcome'] ?? '') === self::WOKE;
        $row = PowerReadiness::query()->firstOrNew(['device_id' => $deviceId]);
        $row->forceFill(['last_wake_outcome' => $woke ? 'woke' : 'did_not_wake'] + ($woke ? ['verified_wake_at' => CarbonImmutable::parse($entry['woke_at'])] : []))->save();
    }

    /**
     * @param  array<string,mixed>  $entry
     * @return array<string,mixed>|null null while the command is still open
     */
    private function fromCommand(string $action, ProtectionCommand $command, array $entry): ?array
    {
        if ($command->status === ProtectionCommand::STATUS_SUCCEEDED) {
            $at = $command->finished_at ? CarbonImmutable::instance($command->finished_at)->utc() : CarbonImmutable::now();
            $entry['outcome'] = self::CONFIRMED;
            $entry['confirmed_at'] = $at->toIso8601String();
            if ($action === 'shutdown') {
                $entry['down_at'] = $at->addSeconds((int) ($entry['delay_seconds'] ?? 0))->toIso8601String();
                $entry['reason'] = 'Shutdown is scheduled on the PC.';
            } else {
                $entry['reason'] = 'The wake signal was sent. DMS cannot see whether the PC started until it checks in.';
            }

            return $entry;
        }
        if (! in_array($command->status, ProtectionCommand::TERMINAL_STATUSES, true)) {
            return null;
        }
        $code = (string) $command->error_code;
        if ($code === 'state_conflict' && $action === 'shutdown') {
            $entry['outcome'] = self::SKIPPED_SIGNED_IN;
            $entry['reason'] = 'Someone is signed in, so the PC was left on.';

            return $entry;
        }
        $message = is_array($command->result_summary) ? (string) ($command->result_summary['message'] ?? '') : '';
        $entry['outcome'] = self::FAILED;
        $entry['reason'] = $command->status === ProtectionCommand::STATUS_EXPIRED ? 'The PC did not pick up the command in time.' : self::plain($code, $message);

        return $entry;
    }

    /** Plain wording for the usual failure codes (the wake-up ones are the common ones). */
    public static function plain(string $code, string $fallback): string
    {
        return match ($code) {
            'no_relay_available' => 'No PC to relay the wake signal on that network.',
            'target_mac_unknown' => 'DMS does not know this PC\'s network address yet (it has not reported its network inventory).',
            'target_network_unknown' => 'DMS does not know this PC\'s IP address yet, so it cannot pick a PC on the same network to relay the wake signal.',
            'target_online' => 'The PC is already on.',
            default => trim($fallback) !== '' ? $fallback : ($code !== '' ? 'The command failed ('.$code.').' : 'The command failed.'),
        };
    }

    public function recount(PowerScheduleRun $run): void
    {
        $c = ['sent' => 0, 'skipped_signed_in' => 0, 'skipped_busy' => 0, 'offline' => 0, 'already_on' => 0, 'failed' => 0];
        foreach ($run->entries() as $e) {
            $o = (string) ($e['outcome'] ?? '');
            $key = in_array($o, [self::SENT, self::CONFIRMED, self::WOKE], true) ? 'sent' : ($o === self::DID_NOT_WAKE ? 'failed' : $o);
            if (isset($c[$key])) {
                $c[$key]++;
            }
        }
        $run->forceFill($c)->save();
    }

    public static function message(PowerSchedule $schedule): string
    {
        $n = $schedule->skip_if_signed_in ? intdiv(self::PROTECTED_DELAY_SECONDS, 60) : (int) $schedule->warn_minutes;
        $when = $n > 0 ? 'This PC shuts down in '.$n.' minute'.($n === 1 ? '' : 's').' (scheduled).' : 'This PC is shutting down now (scheduled).';

        return $when.($schedule->skip_if_signed_in ? ' Save your work.' : ' Save your work and sign out.');
    }

    /**
     * @param  list<string>  $ids
     * @return array<string,Device>
     */
    private function devices(array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (Device::query()->whereIn('id', $chunk)->get() as $d) {
                $out[(string) $d->id] = $d;
            }
        }
        ksort($out);

        return $out;
    }

    /** @return array<string,mixed> */
    private function entry(?Device $d, string $outcome, string $reason): array
    {
        return ['hostname' => (string) ($d?->hostname ?? ''), 'outcome' => $outcome, 'reason' => $reason];
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $code = (string) $e->getCode();
        $msg = strtolower($e->getMessage());

        return in_array($code, ['23000', '23505', '19'], true) || str_contains($msg, 'unique') || str_contains($msg, 'duplicate');
    }
}
