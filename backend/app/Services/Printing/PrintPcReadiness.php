<?php

declare(strict_types=1);

namespace App\Services\Printing;

use App\Models\Device;

/**
 * Which Windows PCs can take printers at all (agent new enough), worked out from the device rows themselves so the overview, the
 * checklist and the refused list agree even when the scheduler has not run yet. Read only; no secrets.
 */
final class PrintPcReadiness
{
    /** Result of the fleet scan, kept for the life of this instance (one request when bound as scoped). */
    private ?array $scanned = null;

    /**
     * @return array{windows:int,ready:int,too_old:array<string,string>} too_old is [device id => host name] of Windows PCs whose agent is too old
     */
    public function scan(): array
    {
        if ($this->scanned !== null) {
            return $this->scanned;
        }

        $windows = 0;
        $ready = 0;
        $tooOld = [];
        Device::query()->select(['id', 'hostname', 'os_name', 'agent_version'])->orderBy('id')->chunk(500, function ($chunk) use (&$windows, &$ready, &$tooOld): void {
            foreach ($chunk as $d) {
                if (! str_contains(strtolower((string) $d->os_name), 'windows')) {
                    continue;
                }
                $windows++;
                if (self::agentOk((string) $d->agent_version)) {
                    $ready++;
                } else {
                    $tooOld[(string) $d->id] = (string) $d->hostname;
                }
            }
        });

        return $this->scanned = ['windows' => $windows, 'ready' => $ready, 'too_old' => $tooOld];
    }

    public static function agentOk(string $version): bool
    {
        $v = preg_replace('/[^0-9.].*$/', '', $version) ?: '0';

        return $v !== '0' && version_compare($v, PrintingRules::MIN_AGENT_VERSION, '>=');
    }
}
