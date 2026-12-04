<?php

namespace App\Services\Protection;

use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEngineRelease;

/**
 * What still keeps DMS Native Protection (vhdx) "experimental", from what this installation has actually done: protected PCs,
 * conversions, freeze/thaw cycles, a tested way back, HTTPS, no critical errors and time in use. It only reports evidence; the
 * label is changed by a person once every criterion holds.
 */
class NativeReadiness
{
    public const MIN_ENGINE = '0.6.7';
    public const MIN_PROTECTED = 3;
    public const MIN_CONVERSIONS = 3;
    public const MIN_MODE_CHANGES = 5;
    public const MIN_DAYS = 14;

    /** @return list<array{key:string,label:string,ok:bool,evidence:string}> */
    public function criteria(): array
    {
        $since = now()->subDays(30);
        $protected = DeviceProtectionState::query()->where('active_provider', 'vhdx')->where('effective_state', 'protected')->get();
        $devices = Device::query()->whereIn('id', $protected->pluck('device_id')->all())->get()->keyBy('id');
        $virtual = $devices->filter(fn (Device $d) => self::isVirtual($d))->count();
        $physical = $devices->count() - $virtual;
        $active = ProtectionEngineRelease::query()->where('status', 'active')->latest()->first();
        $activeVersion = (string) preg_replace('/[^0-9.].*$/', '', (string) $active?->version);
        $count = fn (string $action, string $status, bool $recent = false) => ProtectionCommand::query()->where('action', $action)->where('status', $status)
            ->when($recent, fn ($q) => $q->where('created_at', '>=', $since))->count();
        $conversions = ProtectionCommand::query()->where('action', 'native_install')->where('status', 'succeeded')->distinct()->count('device_id');
        $firstConversion = ProtectionCommand::query()->where('action', 'native_install')->where('status', 'succeeded')->min('finished_at');
        $http = $devices->filter(fn (Device $d) => data_get($d->tags, 'agent_security.transport') === 'http_lab_override')->count();
        $critical = $protected->where('has_critical_error', true)->count();
        $days = $firstConversion ? (int) floor(\Carbon\Carbon::parse($firstConversion)->diffInDays(now())) : 0;

        return [
            ['key' => 'engine', 'label' => 'The active engine has the conversion fixes (0.6.7 or newer)', 'ok' => $active !== null && version_compare($activeVersion, self::MIN_ENGINE, '>='), 'evidence' => $active ? 'Active: '.$active->version : 'No active engine release.'],
            ['key' => 'protected', 'label' => 'At least '.self::MIN_PROTECTED.' PCs protected at the same time', 'ok' => $protected->count() >= self::MIN_PROTECTED, 'evidence' => $protected->count().' protected now'.($devices->isNotEmpty() ? ' ('.$devices->pluck('hostname')->implode(', ').')' : '').'.'],
            ['key' => 'hardware', 'label' => 'Both physical PCs and virtual machines among them', 'ok' => $physical >= 1 && $virtual >= 1, 'evidence' => $physical.' physical, '.$virtual.' virtual.'],
            ['key' => 'conversions', 'label' => 'At least '.self::MIN_CONVERSIONS.' successful conversions, none failed in 30 days', 'ok' => $conversions >= self::MIN_CONVERSIONS && $count('native_install', 'failed', true) === 0, 'evidence' => $conversions.' PC(s) converted; '.$count('native_install', 'failed', true).' failed in the last 30 days.'],
            ['key' => 'cycles', 'label' => 'At least '.self::MIN_MODE_CHANGES.' freeze/thaw changes, none failed in 30 days', 'ok' => $count('set_mode', 'succeeded') >= self::MIN_MODE_CHANGES && $count('set_mode', 'failed', true) === 0, 'evidence' => $count('set_mode', 'succeeded').' succeeded; '.$count('set_mode', 'failed', true).' failed in the last 30 days.'],
            ['key' => 'uninstall', 'label' => 'Uninstall back to the original Windows tested', 'ok' => $count('native_uninstall', 'succeeded') >= 1, 'evidence' => $count('native_uninstall', 'succeeded').' successful uninstall(s).'],
            ['key' => 'recovery', 'label' => 'Recovery boot (once) tested', 'ok' => $count('native_boot_once', 'succeeded') >= 1, 'evidence' => $count('native_boot_once', 'succeeded').' succeeded, '.$count('native_boot_once', 'failed').' failed.'],
            ['key' => 'https', 'label' => 'Protected PCs talk to DMS over HTTPS (no lab HTTP override)', 'ok' => $devices->isNotEmpty() && $http === 0, 'evidence' => $devices->isEmpty() ? 'No protected PCs yet.' : $http.' of '.$devices->count().' still on the lab HTTP override.'],
            ['key' => 'errors', 'label' => 'No critical protection errors on protected PCs', 'ok' => $critical === 0, 'evidence' => $critical.' with a critical error.'],
            ['key' => 'time', 'label' => 'In use for at least '.self::MIN_DAYS.' days since the first conversion', 'ok' => $days >= self::MIN_DAYS, 'evidence' => $firstConversion ? $days.' day(s) since '.\Carbon\Carbon::parse($firstConversion)->format('Y-m-d').'.' : 'No conversion yet.'],
        ];
    }

    public static function isVirtual(Device $device): bool
    {
        $text = implode(' ', array_filter([
            data_get($device->tags, 'inventory.device_identity.model'), data_get($device->tags, 'inventory.device_identity.manufacturer'),
        ]));

        return preg_match('/virtual|vmware|virtualbox|kvm|qemu|hyper-v|xen|parallels/i', $text) === 1;
    }
}
