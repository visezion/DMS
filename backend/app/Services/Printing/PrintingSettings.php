<?php

namespace App\Services\Printing;

use App\Models\ControlPlaneSetting;
use App\Support\Admin\ReadsControlPlaneSettings;

/**
 * The tenant's printing settings (ControlPlaneSetting, tenant-scoped, not secret):
 * printing.enabled (default false), printing.printer_authority (dms | papercut_print_deploy, default dms) and
 * printing.papercut_package_version_id (the uploaded PaperCut client package version, optional, empty when unset).
 */
final class PrintingSettings
{
    use ReadsControlPlaneSettings;

    public const KEY_ENABLED = 'printing.enabled';
    public const KEY_AUTHORITY = 'printing.printer_authority';
    public const KEY_PAPERCUT_PACKAGE = 'printing.papercut_package_version_id';
    public const KEY_NO_SERVER = 'printing.no_print_server';
    public const KEY_PAPERCUT_CLIENT_SERVER = 'printing.papercut_client_server';

    public function enabled(): bool
    {
        return $this->settingBool(self::KEY_ENABLED, false);
    }

    /** "dms" or "papercut_print_deploy"; any other stored value counts as "dms". */
    public function printerAuthority(): string
    {
        $v = $this->settingString(self::KEY_AUTHORITY, 'dms');

        return in_array($v, PrintingRules::AUTHORITIES, true) ? $v : 'dms';
    }

    /** True when DMS deploys printers itself (false with PaperCut Print Deploy: then print_sync carries manage_printers=false). */
    public function managesPrinters(): bool
    {
        return $this->printerAuthority() === 'dms';
    }

    /** The PaperCut client package version id, or null. */
    public function papercutPackageVersionId(): ?string
    {
        $v = $this->settingString(self::KEY_PAPERCUT_PACKAGE, '');

        return $v === '' ? null : $v;
    }

    public function setEnabled(bool $enabled, ?int $by = null): void
    {
        $this->put(self::KEY_ENABLED, $enabled, $by);
    }

    public function setPrinterAuthority(string $authority, ?int $by = null): void
    {
        if (! in_array($authority, PrintingRules::AUTHORITIES, true)) {
            throw new \InvalidArgumentException('Unknown printer authority.');
        }
        $this->put(self::KEY_AUTHORITY, $authority, $by);
    }

    public function setPapercutPackageVersionId(?string $id, ?int $by = null): void
    {
        $this->put(self::KEY_PAPERCUT_PACKAGE, $id ?? '', $by);
    }

    /**
     * The PaperCut server the client connects to (config.properties server-name, server-ip, server-port), set on the PaperCut client
     * page; null when not set there (then the PaperCut connector's address is used, if there is one).
     *
     * @return array{server-name:string,server-ip:string,server-port:string}|null
     */
    public function papercutClientServer(): ?array
    {
        $v = $this->settingArray(self::KEY_PAPERCUT_CLIENT_SERVER, []);
        $candidate = ['server-name' => (string) ($v['server-name'] ?? ''), 'server-ip' => (string) ($v['server-ip'] ?? ''), 'server-port' => (string) ($v['server-port'] ?? '')];
        if (! PrintingRules::paperCutConfig($candidate) || ($candidate['server-name'] === '' && $candidate['server-ip'] === '')) {
            return null;
        }

        return $candidate;
    }

    /** @param  array{server-name:string,server-ip:string,server-port:string}|null  $server */
    public function setPapercutClientServer(?array $server, ?int $by = null): void
    {
        if ($server !== null && ! PrintingRules::paperCutConfig($server)) {
            throw new \InvalidArgumentException('Invalid PaperCut client server.');
        }
        $this->put(self::KEY_PAPERCUT_CLIENT_SERVER, $server ?? [], $by);
    }

    /** True when the admin said they only use direct network printers (no print server): the setup checklist treats that step as done. */
    public function noPrintServer(): bool
    {
        return $this->settingBool(self::KEY_NO_SERVER, false);
    }

    public function setNoPrintServer(bool $value, ?int $by = null): void
    {
        $this->put(self::KEY_NO_SERVER, $value, $by);
    }

    private function put(string $key, mixed $value, ?int $by): void
    {
        ControlPlaneSetting::query()->updateOrCreate(['key' => $key], ['value' => ['value' => $value], 'updated_by' => $by]);
    }
}
