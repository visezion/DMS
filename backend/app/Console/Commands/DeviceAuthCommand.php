<?php

namespace App\Console\Commands;

use App\Domain\Common\DeviceAuthStatus;
use App\Services\AuditLogger;
use App\Services\Settings\SettingsService;
use Illuminate\Console\Command;

class DeviceAuthCommand extends Command
{
    protected $signature = 'dms:device-auth
        {action=status : status | compat | required}
        {--days=30 : Length of the compat window (compat only; max set by dms.device_auth.max_compat_days)}';

    protected $description = 'Show or change the device request-authentication mode (required, or time-boxed compat for devices without a signing key).';

    public function handle(DeviceAuthStatus $status, SettingsService $settings, AuditLogger $audit): int
    {
        $action = strtolower((string) $this->argument('action'));

        if ($action === 'compat') {
            $max = max(1, (int) config('dms.device_auth.max_compat_days', 90));
            $days = max(1, min($max, (int) $this->option('days')));
            $until = now()->addDays($days);
            $settings->set('device_auth.mode', 'compat');
            $settings->set('device_auth.compat_until', $until->toIso8601String());
            $audit->log('device_auth.mode.changed', 'platform_settings', 'device_auth.mode', null, ['mode' => 'compat', 'until' => $until->toIso8601String()], null);
            $this->warn("compat mode enabled until {$until->toDateTimeString()}. Unsigned requests are accepted only from devices that never registered a signing key.");
        } elseif ($action === 'required') {
            $settings->set('device_auth.mode', 'required');
            $settings->forget('device_auth.compat_until');
            $audit->log('device_auth.mode.changed', 'platform_settings', 'device_auth.mode', null, ['mode' => 'required'], null);
            $this->info('required mode enabled: every device request must be signed.');
        } elseif ($action !== 'status') {
            $this->error('Unknown action. Use status, compat or required.');

            return self::FAILURE;
        }

        $summary = $status->summary(200);
        $this->line('Mode: '.$summary['mode'].($summary['compat_until'] ? ' (until '.$summary['compat_until'].')' : ''));
        $this->line('Devices without a request-signing key: '.$summary['unsigned_count']);
        foreach ($summary['unsigned'] as $device) {
            $this->line(sprintf('  %s  %s  last seen %s', $device['id'], $device['hostname'] ?? '-', $device['last_seen_at'] ?? 'never'));
        }
        if ($summary['unsigned_count'] > 0) {
            $this->line('These devices must be re-enrolled (new enrollment token) before the compat window ends or after switching to required.');
        }

        return self::SUCCESS;
    }
}
