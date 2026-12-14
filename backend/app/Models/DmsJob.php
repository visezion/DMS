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

    /** Status of a job held until an admin confirms it with their password, and the job types that are always held. */
    public const HELD_STATUS = 'awaiting_approval';
    public const HELD_JOB_TYPES = ['run_command'];

    /**
     * Raw command jobs (run_command) are held until an admin confirms them with their password, whatever creates them; see
     * App\Services\Jobs\PrivilegedJobApproval. Check-in never hands out a held job.
     */
    protected static function booted(): void
    {
        static::creating(function (DmsJob $job): void {
            // Only the code-signing trust sync may create codesign_trust jobs (see CodeSigningJobGuard).
            \App\Services\Trust\CodeSigningJobGuard::assertCreatable(
                (string) $job->job_type,
                is_array($job->payload) ? $job->payload : [],
                $job->created_by,
            );
            if (in_array((string) $job->job_type, self::HELD_JOB_TYPES, true) && in_array($job->status ?? 'queued', ['queued', 'pending', null], true)) {
                $job->status = self::HELD_STATUS;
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
