<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DmsJob extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use HasUuids;

    protected $table = 'jobs';
    protected $guarded = [];
    public $incrementing = false;
    protected $keyType = 'string';

    /**
     * Raw command jobs (run_command) are held for a second person's approval whatever creates them; see
     * App\Services\Jobs\PrivilegedJobApproval. Check-in never hands out a held job.
     */
    protected static function booted(): void
    {
        static::creating(function (DmsJob $job): void {
            if (\App\Services\Jobs\PrivilegedJobApproval::requires((string) $job->job_type) && in_array($job->status ?? 'queued', ['queued', 'pending', null], true)) {
                $job->status = \App\Services\Jobs\PrivilegedJobApproval::STATUS;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'not_before' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
