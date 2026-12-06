<?php

use App\Models\PolicyVersion;
use App\Services\Policies\PolicyCommandClassifier;
use App\Services\Policies\PrivilegedExecutionService;
use App\Support\Tenancy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Marks every existing policy version with its execution class and content hash.
 *
 * Backward compatibility: a privileged version that was already assigned or already sent to a device before this release keeps
 * working. It gets a grandfathered approval bound to its current content (never expires, no second person was involved). The first
 * edit changes the content hash, which invalidates it, and the edited content needs a real approval. Versions that were never
 * assigned or sent get no approval: their first dispatch needs one.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasColumn('policy_versions', 'execution_class')) {
            return;
        }

        Tenancy::runAsPlatform(function (): void {
            $service = app(PrivilegedExecutionService::class);

            $used = [];
            foreach (DB::table('policy_assignments')->distinct()->pluck('policy_version_id') as $id) {
                $used[(string) $id] = true;
            }
            foreach (DB::table('jobs')->where('job_type', 'apply_policy')->select('payload')->cursor() as $row) {
                $payload = is_string($row->payload) ? json_decode($row->payload, true) : null;
                if (is_array($payload) && ! empty($payload['policy_version_id'])) {
                    $used[(string) $payload['policy_version_id']] = true;
                }
            }

            PolicyVersion::query()->orderBy('id')->chunk(100, function ($versions) use ($service, $used): void {
                foreach ($versions as $version) {
                    $analysis = $service->analyze($version);
                    $version->forceFill([
                        'execution_class' => $analysis['class'],
                        'content_sha256' => $analysis['content_sha256'],
                        'classified_at' => now(),
                    ])->saveQuietly();

                    if ($analysis['class'] !== PolicyCommandClassifier::PRIVILEGED || ! isset($used[(string) $version->id])) {
                        continue;
                    }
                    if (DB::table('approval_requests')->where('request_type', PrivilegedExecutionService::REQUEST_TYPE)->where('request_ref_id', $version->id)->exists()) {
                        continue;
                    }
                    DB::table('approval_requests')->insert([
                        'id' => (string) Str::uuid(),
                        'tenant_id' => DB::table('policy_versions')->where('id', $version->id)->value('tenant_id'),
                        'request_type' => PrivilegedExecutionService::REQUEST_TYPE,
                        'request_ref_id' => $version->id,
                        'risk_level' => 'high',
                        'reason' => 'Already assigned or sent to devices before privileged execution approval existed.',
                        'requested_by' => null,
                        'required_role' => PrivilegedExecutionService::PERMISSION,
                        'status' => 'approved',
                        'expires_at' => null,
                        'decided_by' => null,
                        'decided_at' => now(),
                        'decision_note' => 'Grandfathered by the upgrade. Any edit needs a new approval by a second person.',
                        'content_sha256' => $analysis['content_sha256'],
                        'first_dispatched_at' => now(),
                        'grandfathered' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });
        });
    }

    public function down(): void
    {
        DB::table('approval_requests')->where('request_type', PrivilegedExecutionService::REQUEST_TYPE)->where('grandfathered', true)->delete();
    }
};
