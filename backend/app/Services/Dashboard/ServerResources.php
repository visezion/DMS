<?php

namespace App\Services\Dashboard;

/**
 * What the DMS server itself has in use: processor load, memory and disk. Read from the operating system when the page opens;
 * a value the server cannot read (processor load and memory on Windows) is null, so the page says "not available" instead of a number.
 */
class ServerResources
{
    /**
     * @return array{cpu:?array{percent:int,load:float,cores:int},memory:?array{percent:int,used:int,total:int},disk:?array{percent:int,used:int,total:int}}
     */
    public function read(): array
    {
        return ['cpu' => $this->cpu(), 'memory' => $this->memory(), 'disk' => $this->disk()];
    }

    /** One-minute load average as a share of the processor cores (Linux and macOS only). */
    private function cpu(): ?array
    {
        if (PHP_OS_FAMILY === 'Windows' || ! function_exists('sys_getloadavg')) {
            return null;
        }
        $load = @sys_getloadavg();
        if (! is_array($load) || ! isset($load[0])) {
            return null;
        }
        $cores = $this->cores();

        return ['percent' => (int) min(100, round($load[0] / $cores * 100)), 'load' => round((float) $load[0], 2), 'cores' => $cores];
    }

    private function cores(): int
    {
        $info = @file_get_contents('/proc/cpuinfo');
        $count = is_string($info) ? preg_match_all('/^processor\s*:/m', $info) : 0;

        return max(1, (int) $count);
    }

    /** Memory in use from /proc/meminfo (MemTotal minus MemAvailable). Linux only. */
    private function memory(): ?array
    {
        $info = PHP_OS_FAMILY === 'Linux' ? @file_get_contents('/proc/meminfo') : false;
        if (! is_string($info)
            || preg_match('/^MemTotal:\s+(\d+)\s*kB/m', $info, $total) !== 1
            || preg_match('/^MemAvailable:\s+(\d+)\s*kB/m', $info, $available) !== 1) {
            return null;
        }
        $totalBytes = (int) $total[1] * 1024;
        $used = max(0, $totalBytes - (int) $available[1] * 1024);

        return $totalBytes > 0 ? ['percent' => (int) round($used / $totalBytes * 100), 'used' => $used, 'total' => $totalBytes] : null;
    }

    /** The disk that holds DMS's storage folder. */
    private function disk(): ?array
    {
        $path = storage_path();
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);
        if (! is_float($total) || ! is_float($free) || $total <= 0) {
            return null;
        }
        $used = (int) ($total - $free);

        return ['percent' => (int) round($used / $total * 100), 'used' => $used, 'total' => (int) $total];
    }
}
