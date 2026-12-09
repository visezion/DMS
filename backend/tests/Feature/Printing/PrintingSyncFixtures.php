<?php

namespace Tests\Feature\Printing;

use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Printing\Printer;
use App\Models\Printing\PrinterAssignment;
use App\Services\Printing\PrintingRules;
use App\Services\Printing\PrintingSettings;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;

/** Shared builders for the print sync engine tests (standalone mode, one organization). */
trait PrintingSyncFixtures
{
    use CreatesProtectionFixtures;

    protected function printingOn(string $authority = 'dms'): void
    {
        $settings = app(PrintingSettings::class);
        $settings->setEnabled(true);
        $settings->setPrinterAuthority($authority);
    }

    protected function ippPrinter(string $name, string $queue = 'lab1', array $extra = []): Printer
    {
        return Printer::query()->create($extra + [
            'id' => (string) Str::uuid(), 'name' => $name, 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org:631/printers/'.$queue, 'enabled' => true,
        ]);
    }

    protected function assign(Printer $printer, string $type, string $targetId): PrinterAssignment
    {
        return PrinterAssignment::query()->create(['id' => (string) Str::uuid(), 'printer_id' => $printer->id, 'target_type' => $type, 'target_id' => $targetId]);
    }

    protected function connector(string $kind, array $config): ConnectorInstance
    {
        return ConnectorInstance::query()->create(['id' => (string) Str::uuid(), 'connector' => $kind, 'name' => $kind, 'enabled' => true, 'config' => $config, 'secrets' => []]);
    }

    /** @return list<DmsJob> the print_sync jobs of a device, oldest first */
    protected function syncJobs(Device $device): array
    {
        return DmsJob::query()->where('job_type', PrintingRules::JOB_SYNC)->where('target_id', $device->id)->orderBy('created_at')->orderBy('id')->get()->all();
    }

    protected function runOf(DmsJob $job): JobRun
    {
        return JobRun::query()->where('job_id', $job->id)->firstOrFail();
    }
}
