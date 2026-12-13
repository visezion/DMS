<?php

namespace App\Console\Commands;

use App\Models\ConnectorInstance;
use App\Services\Printing\PaperCutStatus;
use App\Services\Printing\PrintReconciler;
use App\Support\Tenancy;
use Illuminate\Console\Command;
use Throwable;

/**
 * Scheduled printing work, once per organization: the reconcile (queue print_sync for PCs whose printers differ from what was
 * applied) and, when the PaperCut stream is installed, the PaperCut health refresh.
 */
class PrintingTickCommand extends Command
{
    protected $signature = 'dms:printing:tick';
    protected $description = 'Reconcile printers on PCs with what is assigned, and refresh the PaperCut status';

    public function handle(PrintReconciler $reconciler): int
    {
        $totals = ['checked' => 0, 'queued' => 0, 'refused' => 0, 'discovered' => 0];
        Tenancy::eachTenant(function () use (&$totals, $reconciler): void {
            try {
                foreach ($reconciler->run() as $k => $n) {
                    $totals[$k] += $n;
                }
            } catch (Throwable $e) {
                report($e);
            }
            try {
                app(\App\Services\Printing\PrintCaptureService::class)->expireStale();
            } catch (Throwable $e) {
                report($e);
            }
            try {
                $papercut = ConnectorInstance::firstEnabled('papercut');
                if ($papercut !== null) {
                    app(PaperCutStatus::class)->refresh($papercut);
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
        $this->info("Printing: checked {$totals['checked']} PC(s), queued {$totals['queued']}, refused {$totals['refused']}, new {$totals['discovered']}.");

        return self::SUCCESS;
    }
}
