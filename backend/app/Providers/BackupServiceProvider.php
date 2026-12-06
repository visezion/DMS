<?php

namespace App\Providers;

use App\Models\AgentPolicy;
use App\Models\ConnectorInstance;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Services\Backup\ConfigVersionService;
use App\Services\Backup\EndpointBackupService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Backup and disaster recovery wiring (docs/strategy/BACKUP_AND_DR.md): the schedule, the model hooks that record configuration versions,
 * and the hook that stores the results of endpoint backup jobs. Everything is wrapped so a failure here can never break the change or the
 * agent upload it observes.
 */
class BackupServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $capture = static function (callable $fn): void {
            try {
                $fn(app(ConfigVersionService::class));
            } catch (Throwable $e) {
                report($e);
            }
        };

        Policy::saved(fn (Policy $p) => $capture(fn ($s) => $s->capturePolicy($p->id)));
        PolicyVersion::saved(fn (PolicyVersion $v) => $capture(fn ($s) => $s->capturePolicy((string) $v->policy_id)));
        PolicyRule::saved(function (PolicyRule $r) use ($capture) {
            $policyId = PolicyVersion::query()->withoutGlobalScopes()->where('id', $r->policy_version_id)->value('policy_id');
            $policyId && $capture(fn ($s) => $s->capturePolicy((string) $policyId));
        });
        AgentPolicy::saved(fn (AgentPolicy $p) => $capture(fn ($s) => $s->captureAgentPolicy($p)));
        ConnectorInstance::saved(fn (ConnectorInstance $i) => $capture(fn ($s) => $s->captureIntegration($i)));

        JobRun::updated(function (JobRun $run): void {
            if (! in_array($run->status, ['success', 'failed'], true) || ! $run->wasChanged(['status', 'result_payload'])) {
                return;
            }
            try {
                $job = DmsJob::query()->withoutGlobalScopes()->find($run->job_id);
                if ($job && EndpointBackupService::isBackupJobType($job->job_type)) {
                    app(EndpointBackupService::class)->ingest($run, $job);
                }
            } catch (Throwable $e) {
                report($e);
            }
        });

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('dms:backup tick')->everyMinute()->withoutOverlapping(180);
        });
    }
}
