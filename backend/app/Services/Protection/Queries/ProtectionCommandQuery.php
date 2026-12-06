<?php

namespace App\Services\Protection\Queries;

use App\Models\ApprovalRequest;
use App\Models\Device;
use App\Models\ProtectionCommand;
use App\Services\Protection\ProtectionPresenter;
use App\Services\Protection\ProtectionTime;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Command history: list with filters, single command, batch view.
 *
 * Filters: device_id, batch_id, action (csv), status (csv), origin, requested_by, from, to (created_at),
 * search (device hostname or command/batch id).
 */
class ProtectionCommandQuery
{
    /**
     * @param  array<string,mixed>  $filters
     */
    public function builder(array $filters = []): Builder
    {
        $query = ProtectionCommand::query();

        foreach (['device_id', 'batch_id', 'origin'] as $column) {
            if (! empty($filters[$column])) {
                $query->where($column, (string) $filters[$column]);
            }
        }
        if (! empty($filters['requested_by'])) {
            $query->where('requested_by', (int) $filters['requested_by']);
        }
        foreach (['action', 'status'] as $column) {
            if (! empty($filters[$column])) {
                $values = is_array($filters[$column]) ? $filters[$column] : explode(',', (string) $filters[$column]);
                $query->whereIn($column, array_values(array_filter(array_map('trim', $values))));
            }
        }
        if (! empty($filters['from']) && ($from = ProtectionTime::parse($filters['from'])) !== null) {
            $query->where('created_at', '>=', $from);
        }
        if (! empty($filters['to']) && ($to = ProtectionTime::parse($filters['to'])) !== null) {
            $query->where('created_at', '<=', $to);
        }
        if (isset($filters['search']) && trim((string) $filters['search']) !== '') {
            $term = trim((string) $filters['search']);
            $like = Like::contains($term);
            $query->where(function ($q) use ($like, $term): void {
                $q->where('id', $term)->orWhere('batch_id', $term)
                    ->orWhereIn('device_id', Device::query()->select('id')->whereRaw("LOWER(hostname) LIKE ? ESCAPE '!'", [$like]));
            });
        }

        return $query;
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return LengthAwarePaginator<int,array<string,mixed>>
     */
    public function paginate(array $filters = [], int $perPage = 25, ?int $page = null): LengthAwarePaginator
    {
        $perPage = max(1, min(200, $perPage));
        $paginator = $this->builder($filters)->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);

        $hostnames = Device::query()->whereIn('id', $paginator->getCollection()->pluck('device_id')->unique()->all())->pluck('hostname', 'id');
        $paginator->setCollection($paginator->getCollection()->map(fn (ProtectionCommand $c) => ProtectionPresenter::command($c, $hostnames[$c->device_id] ?? null)));

        return $paginator;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function find(string $commandId): ?array
    {
        $command = ProtectionCommand::query()->find($commandId);
        if ($command === null) {
            return null;
        }

        $hostname = Device::query()->whereKey($command->device_id)->value('hostname');
        $approval = $command->approval_request_id !== null ? ApprovalRequest::query()->find($command->approval_request_id) : null;

        return ProtectionPresenter::command($command, $hostname, $approval);
    }

    /**
     * A bulk request: counts per status plus every command in it.
     *
     * @return array<string,mixed>|null
     */
    public function batch(string $batchId): ?array
    {
        $commands = ProtectionCommand::query()->where('batch_id', $batchId)->orderBy('created_at')->get();
        if ($commands->isEmpty()) {
            return null;
        }

        $hostnames = Device::query()->whereIn('id', $commands->pluck('device_id')->all())->pluck('hostname', 'id');
        $approvalId = $commands->pluck('approval_request_id')->filter()->first();
        $approval = $approvalId !== null ? ApprovalRequest::query()->find($approvalId) : null;

        return [
            'batch_id' => $batchId,
            'action' => $commands->first()->action,
            'total' => $commands->count(),
            'by_status' => $commands->countBy('status')->all(),
            'approval' => $approval !== null ? ProtectionPresenter::approval($approval) : null,
            'commands' => $commands->map(fn (ProtectionCommand $c) => ProtectionPresenter::command($c, $hostnames[$c->device_id] ?? null))->all(),
        ];
    }
}
