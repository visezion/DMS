<?php

namespace App\Services\Backup;

use App\Models\Backup\BackupRun;
use Illuminate\Support\Carbon;

/** Decides, once a minute, whether a scheduled backup (or the daily structural verification of the newest one) is due. */
class BackupScheduler
{
    public function __construct(private readonly BackupSettings $settings, private readonly BackupVerifier $verifier)
    {
    }

    public function due(?Carbon $now = null): bool
    {
        $cfg = $this->settings->all();
        if (empty($cfg['enabled']) || (string) $cfg['recipient'] === '') {
            return false;
        }
        $now ??= now();
        if (BackupRun::query()->where('status', 'running')->where('created_at', '>', $now->copy()->subHours(3))->exists()) {
            return false;
        }
        $lastAttempt = BackupRun::query()->max('created_at');
        $lastAttempt = $lastAttempt ? Carbon::parse($lastAttempt) : null;
        // A failed attempt is retried after 30 minutes, not every minute.
        if (BackupRun::query()->where('status', 'failed')->where('created_at', '>', $now->copy()->subMinutes(30))->exists()) {
            return false;
        }
        $lastOk = BackupRun::query()->where('status', 'success')->max('finished_at');
        $lastOk = $lastOk ? Carbon::parse($lastOk) : null;

        if ($cfg['frequency'] === 'hourly') {
            return $lastOk === null || $lastOk->lte($now->copy()->subMinutes(58));
        }
        [$h, $m] = array_map('intval', explode(':', (string) $cfg['time']) + [0, 0]);
        $slot = $now->copy()->setTime($h, $m);
        if ($cfg['frequency'] === 'weekly') {
            $slot = $now->copy()->startOfWeek(Carbon::SUNDAY)->addDays((int) $cfg['weekday'])->setTime($h, $m);
            if ($slot->gt($now)) {
                $slot->subWeek();
            }
        } elseif ($slot->gt($now)) {
            $slot->subDay();
        }

        return $lastOk === null || $lastOk->lt($slot);
    }

    /** One structural check (checksum, framing, manifest) per day for the newest backup, so silent corruption is noticed. */
    public function verifyDue(): bool
    {
        $latest = $this->verifier->latest();

        return $latest !== null && ($latest->verified_at === null || $latest->verified_at->lt(now()->subDay()));
    }

    public function runVerify(): void
    {
        if (($latest = $this->verifier->latest()) !== null) {
            $this->verifier->verify($latest);
        }
    }
}
