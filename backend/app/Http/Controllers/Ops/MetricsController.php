<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Controller;
use App\Models\ControlPlaneSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Prometheus metrics for the people who run DMS (GET /metrics, text exposition format 0.0.4). Off (404) unless DMS_METRICS_TOKEN
 * is set; the scraper sends it as a bearer token. Only counts and timestamps across all organisations: no names, addresses, user
 * names or secrets. One failing query never fails the scrape; dms_metrics_errors counts them.
 */
class MetricsController extends Controller
{
    /** @var list<string> */
    private array $lines = [];

    private int $errors = 0;

    public function __invoke(Request $request): Response
    {
        $token = (string) config('dms.metrics.token', '');
        if ($token === '') {
            abort(404);
        }
        $given = (string) $request->bearerToken();
        if ($given === '' || ! hash_equals(hash('sha256', $token), hash('sha256', $given))) {
            return response('unauthorized', 401, ['WWW-Authenticate' => 'Bearer']);
        }

        $this->gauge('dms_up', 'The DMS backend answers.', [[[], 1]]);
        $this->section('dms_devices', 'Enrolled devices by state (online: seen in the last 2 minutes).', function () {
            $total = DB::table('devices')->count();
            $online = DB::table('devices')->whereNotIn('status', ['pending', 'quarantined'])->where('last_seen_at', '>', now()->subMinutes(2))->count();
            $stale = DB::table('devices')->where(fn ($q) => $q->whereNull('last_seen_at')->orWhere('last_seen_at', '<', now()->subDays(7)))->count();

            return [[['state' => 'total'], $total], [['state' => 'online'], $online], [['state' => 'unseen_7d'], $stale]];
        });
        $this->section('dms_jobs', 'Jobs by status.', fn () => DB::table('jobs')->selectRaw('status, count(*) as n')->groupBy('status')->get()
            ->map(fn ($r) => [['status' => (string) $r->status], (int) $r->n])->all());
        $this->section('dms_job_runs', 'Job runs by status.', fn () => DB::table('job_runs')->selectRaw('status, count(*) as n')->groupBy('status')->get()
            ->map(fn ($r) => [['status' => (string) $r->status], (int) $r->n])->all());
        $this->section('dms_approval_requests_pending', 'Approval requests waiting for a person, by type.', fn () => DB::table('approval_requests')->where('status', 'pending')
            ->selectRaw('request_type, count(*) as n')->groupBy('request_type')->get()->map(fn ($r) => [['type' => (string) $r->request_type], (int) $r->n])->all());
        $this->section('dms_queue_failed_jobs', 'Background jobs that failed and wait for a retry or a look.', fn () => [[[], DB::table((string) config('queue.failed.table', 'queue_failed_jobs'))->count()]]);
        $this->section('dms_backup_last_success_timestamp_seconds', 'When the last successful server backup finished (0: never).', function () {
            $last = DB::table('backup_runs')->where('status', 'success')->max('finished_at');

            return [[[], $last ? strtotime((string) $last.' UTC') : 0]];
        });
        $this->section('dms_directory_sync_last_finished_timestamp_seconds', 'When the last directory sync of each source finished.', fn () => $this->reports('directory.sync.last.', 'source', 'finished_at'));
        $this->section('dms_directory_sync_aborted', 'Whether the last directory sync of each source was stopped (1) or finished (0).', fn () => $this->reports('directory.sync.last.', 'source', 'aborted'));
        $this->section('dms_identity_lifecycle_last_finished_timestamp_seconds', 'When the last account lifecycle run finished.', fn () => $this->reports('identity.lifecycle.last', null, 'finished_at'));
        $this->section('dms_identity_lifecycle_aborted', 'Whether the last account lifecycle run was stopped (1).', fn () => $this->reports('identity.lifecycle.last', null, 'aborted'));
        $this->section('dms_identity_lifecycle_placement_aborted', 'Whether role rules were held back in the last lifecycle run (1).', fn () => $this->reports('identity.lifecycle.last', null, 'placement_aborted'));
        $this->section('dms_audit_log_entries', 'Audit log entries.', fn () => [[[], DB::table('audit_logs')->count()]]);
        $this->gauge('dms_metrics_errors', 'Metric queries that failed during this scrape.', [[[], $this->errors]]);

        return response(implode("\n", $this->lines)."\n", 200, ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    /**
     * Values from stored run reports (control_plane_settings). Timestamps as unix seconds, flags as 0/1.
     *
     * @return list<array{0:array<string,string>,1:int|float}>
     */
    private function reports(string $keyPrefix, ?string $label, string $field): array
    {
        $rows = $label === null
            ? ControlPlaneSetting::query()->whereKey($keyPrefix)->get()
            : ControlPlaneSetting::query()->where('key', 'like', $keyPrefix.'%')->get();
        $out = [];
        foreach ($rows as $row) {
            $report = is_array($row->value) ? ($row->value['value'] ?? null) : null;
            if (! is_array($report)) {
                continue;
            }
            $value = $field === 'finished_at'
                ? (empty($report['finished_at']) ? 0 : (int) strtotime((string) $report['finished_at']))
                : (empty($report[$field]) ? 0 : 1);
            $out[] = [$label === null ? [] : [$label => substr((string) $row->key, strlen($keyPrefix))], $value];
        }

        return $out;
    }

    private function section(string $name, string $help, callable $values): void
    {
        try {
            $this->gauge($name, $help, $values());
        } catch (Throwable) {
            $this->errors++;
        }
    }

    /** @param list<array{0:array<string,string>,1:int|float}> $samples */
    private function gauge(string $name, string $help, array $samples): void
    {
        $this->lines[] = '# HELP '.$name.' '.$help;
        $this->lines[] = '# TYPE '.$name.' gauge';
        foreach ($samples as [$labels, $value]) {
            $pairs = [];
            foreach ($labels as $k => $v) {
                $pairs[] = $k.'="'.str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], (string) $v).'"';
            }
            $this->lines[] = $name.($pairs === [] ? '' : '{'.implode(',', $pairs).'}').' '.(is_float($value) ? $value : (int) $value);
        }
    }
}
