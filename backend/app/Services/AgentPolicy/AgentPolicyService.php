<?php

namespace App\Services\AgentPolicy;

use App\Models\AgentPolicy;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Security\ActionConfirmation;
use App\Services\Trust\TrustRootService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Server side of the agent policy contract (agent: Security/AgentPolicy.cs, schema dms.agent-policy.v1).
 *
 * Definitions live per scope (group or device). Publishing creates one signed `set_agent_policy` job per target device whose
 * payload is that device's EFFECTIVE policy (device definition wins over the most recently activated group definition).
 * The payload `version` is a global strictly increasing counter (agent_policy_revisions) taken at publish time, so the agent's
 * "never go backwards" rule cannot be tripped by a scope change.
 *
 * Enabling run_command, or widening its allowlist, asks the acting admin for their own password: with it the definition is
 * activated at once (audited), without it nothing is stored. A definition that is still `pending` from before stays decidable:
 * a user with remediation.approve (the requester may do it) approves it with their password. Nothing is sent before that.
 */
class AgentPolicyService
{
    public const SCHEMA = 'dms.agent-policy.v1';
    public const JOB_TYPE = 'set_agent_policy';
    public const APPROVAL_PERMISSION = 'remediation.approve';

    public function __construct(
        private readonly TrustRootService $trust,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * Validates user input into the stored settings shape. Unknown keys are dropped.
     *
     * @param  array<string,mixed>  $input
     * @return array{run_command_enabled:bool,run_command_allowlist_sha256:array<int,string>,download_origins:array<int,string>,require_package_signature:bool,inventory_full_interval_minutes:?int,inventory_collect_interval_seconds:?int}
     */
    public function normalize(array $input): array
    {
        $allow = [];
        foreach ($this->lines($input['run_command_allowlist_sha256'] ?? []) as $hash) {
            $hash = strtolower($hash);
            if (preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
                throw new InvalidArgumentException("Allowlist entry is not a SHA-256 (64 hex characters): \"{$hash}\"");
            }
            $allow[$hash] = true;
        }

        $origins = [];
        foreach ($this->lines($input['download_origins'] ?? []) as $origin) {
            $origins[$this->normalizeOrigin($origin)] = true;
        }

        $requireSignature = filter_var($input['require_package_signature'] ?? false, FILTER_VALIDATE_BOOL);
        if ($requireSignature && ! $this->trust->isInitialised()) {
            throw new InvalidArgumentException('Package signatures cannot be required before a trust root exists (php artisan dms:trust-root init): agents would refuse every package.');
        }

        return [
            'run_command_enabled' => filter_var($input['run_command_enabled'] ?? false, FILTER_VALIDATE_BOOL),
            'run_command_allowlist_sha256' => array_slice(array_keys($allow), 0, 500),
            'download_origins' => array_slice(array_keys($origins), 0, 50),
            'require_package_signature' => $requireSignature,
            'inventory_full_interval_minutes' => $this->optionalInt($input['inventory_full_interval_minutes'] ?? null, 15, 1440, 'Full inventory interval'),
            'inventory_collect_interval_seconds' => $this->optionalInt($input['inventory_collect_interval_seconds'] ?? null, 60, 3600, 'Inventory collect interval'),
        ];
    }

    /**
     * Stores a new definition for a scope and returns it `active` (superseding the previous one). When it enables or widens
     * run_command the acting admin must give their own password ($password): a wrong or missing one throws a ValidationException
     * on confirm_password and nothing is stored. Without a human user such a definition stays `pending` until one admin confirms it.
     *
     * @param  array<string,mixed>  $input
     */
    public function propose(string $scopeType, string $scopeId, array $input, ?User $user, mixed $password = null, bool $confirmed = false): AgentPolicy
    {
        if (! in_array($scopeType, ['group', 'device'], true)) {
            throw new InvalidArgumentException('Scope must be group or device.');
        }
        $settings = $this->normalize($input);
        $previous = $this->activeFor($scopeType, $scopeId);
        $needsApproval = $this->loosensRunCommand($settings, $previous?->settings);
        if ($needsApproval && $user !== null) {
            if (! $confirmed) { // $confirmed: the caller already checked the password (outside its own transaction, so a denial stays audited)
                $this->confirm($user, $password, $scopeType, $scopeId, $input);
            }
            $confirmed = true;
        } else {
            $confirmed = false;
        }

        $policy = AgentPolicy::query()->create([
            'id' => (string) Str::uuid(),
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'settings' => $settings,
            'status' => 'pending',
            'requires_approval' => $needsApproval,
            'requested_by' => $user?->id,
        ]);
        $this->audit->log('agent_policy.proposed', 'agent_policy', $policy->id, null, ['scope' => "{$scopeType}:{$scopeId}", 'settings' => $settings, 'requires_approval' => $needsApproval], $user?->id);

        if (! $needsApproval) {
            $this->activate($policy, $user, 'no confirmation needed');
        } elseif ($confirmed) {
            $this->activate($policy, $user, 'confirmed with a password');
        }

        return $policy->refresh();
    }

    /** Whether proposing $input for the scope would enable or widen run_command (so the admin's password is needed). */
    public function needsConfirmation(string $scopeType, string $scopeId, array $input): bool
    {
        return $this->loosensRunCommand($this->normalize($input), $this->activeFor($scopeType, $scopeId)?->settings);
    }

    /** Checks the password for enabling or widening run_command on a scope; throws a ValidationException on confirm_password. */
    public function confirm(User $user, mixed $password, string $scopeType, string $scopeId, array $input = []): void
    {
        app(ActionConfirmation::class)->require($user, $password, 'agent_policy.run_command', 'agent_policy', "{$scopeType}:{$scopeId}");
    }

    /** Confirms a definition that is still pending (the requester may do it) with the approver's own password. */
    public function approve(AgentPolicy $policy, User $approver, ?string $note = null, mixed $password = null): AgentPolicy
    {
        if ($policy->status !== 'pending') {
            throw new InvalidArgumentException('Only a pending policy can be approved.');
        }
        if (! $approver->hasPermission(self::APPROVAL_PERMISSION)) {
            throw new InvalidArgumentException('Approving needs the '.self::APPROVAL_PERMISSION.' permission.');
        }
        app(ActionConfirmation::class)->require($approver, $password, 'agent_policy.run_command', 'agent_policy', (string) $policy->id);
        $this->activate($policy, $approver, $note);

        return $policy->refresh();
    }

    public function reject(AgentPolicy $policy, User $user, ?string $note = null): AgentPolicy
    {
        if ($policy->status !== 'pending') {
            throw new InvalidArgumentException('Only a pending policy can be rejected.');
        }
        $policy->forceFill(['status' => 'rejected', 'decided_by' => $user->id, 'decided_at' => now(), 'decision_note' => $note])->save();
        $this->audit->log('agent_policy.rejected', 'agent_policy', $policy->id, null, ['note' => $note], $user->id);

        return $policy->refresh();
    }

    public function activeFor(string $scopeType, string $scopeId): ?AgentPolicy
    {
        return AgentPolicy::query()
            ->where('scope_type', $scopeType)->where('scope_id', $scopeId)->where('status', 'active')
            ->orderByDesc('decided_at')->orderByDesc('created_at')->first();
    }

    /**
     * Effective settings for a device: its own active definition, else the most recently activated group definition.
     *
     * @return array<string,mixed>|null
     */
    public function effectiveSettings(Device|string $device): ?array
    {
        $deviceId = $device instanceof Device ? $device->id : $device;
        $own = $this->activeFor('device', $deviceId);
        if ($own) {
            return $own->settings;
        }
        $groupIds = DB::table('device_group_memberships')->where('device_id', $deviceId)->pluck('device_group_id')->all();
        if ($groupIds === []) {
            return null;
        }
        $group = AgentPolicy::query()->where('scope_type', 'group')->whereIn('scope_id', $groupIds)->where('status', 'active')
            ->orderByDesc('decided_at')->orderByDesc('created_at')->first();

        return $group?->settings;
    }

    /**
     * The `AgentPolicy` JSON the agent receives (docs: dms.agent-policy.v1). Absent inventory keys mean "agent default".
     *
     * @param  array<string,mixed>|null  $settings  null = nothing defined: the closed default (everything off)
     * @return array<string,mixed>
     */
    public function agentPayload(?array $settings, int $version): array
    {
        $settings = $settings ?? $this->normalize([]);
        $inventory = array_filter([
            'full_interval_minutes' => $settings['inventory_full_interval_minutes'] ?? null,
            'collect_interval_seconds' => $settings['inventory_collect_interval_seconds'] ?? null,
        ], fn ($v) => $v !== null);

        return [
            'schema' => self::SCHEMA,
            'version' => $version,
            'run_command' => [
                'enabled' => (bool) ($settings['run_command_enabled'] ?? false),
                'allowlist_sha256' => array_values($settings['run_command_allowlist_sha256'] ?? []),
            ],
            'download_origins' => array_values($settings['download_origins'] ?? []),
            'require_package_signature' => (bool) ($settings['require_package_signature'] ?? false),
            // Agent updates and software installs are verified against the pinned root (the server signs packages with it).
            'package_signing_keys' => [],
            'inventory' => (object) $inventory,
        ];
    }

    /**
     * Sends the effective policy to the devices in scope (one job per device). Returns the number of jobs.
     *
     * @return array{revision:int,jobs:int}
     */
    public function publish(AgentPolicy $policy, ?User $user = null): array
    {
        if ($policy->status !== 'active') {
            throw new InvalidArgumentException('Only an active (approved) policy can be sent.');
        }

        $deviceIds = $policy->scope_type === 'device'
            ? [$policy->scope_id]
            : DB::table('device_group_memberships')->where('device_group_id', $policy->scope_id)->pluck('device_id')->all();
        $deviceIds = Device::query()->whereIn('id', $deviceIds)->pluck('id')->all();

        $revision = (int) DB::table('agent_policy_revisions')->insertGetId(['agent_policy_id' => $policy->id, 'created_at' => now()]);
        $jobs = 0;
        foreach ($deviceIds as $deviceId) {
            $payload = $this->agentPayload($this->effectiveSettings($deviceId), $revision);
            $job = DmsJob::query()->create([
                'id' => (string) Str::uuid(),
                'job_type' => self::JOB_TYPE,
                'status' => 'queued',
                'priority' => 120,
                'payload' => $payload,
                'target_type' => 'device',
                'target_id' => $deviceId,
                'created_by' => $user?->id,
            ]);
            JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $deviceId, 'status' => 'pending', 'next_retry_at' => null]);
            $jobs++;
        }

        $policy->forceFill(['last_revision' => $revision, 'published_at' => now()])->save();
        $this->audit->log('agent_policy.published', 'agent_policy', $policy->id, null, ['revision' => $revision, 'jobs' => $jobs, 'scope' => "{$policy->scope_type}:{$policy->scope_id}"], $user?->id);

        return ['revision' => $revision, 'jobs' => $jobs];
    }

    /**
     * @param  array<string,mixed>  $new
     * @param  array<string,mixed>|null  $previous
     */
    public function loosensRunCommand(array $new, ?array $previous): bool
    {
        if (! ($new['run_command_enabled'] ?? false)) {
            return false;
        }
        if (! ($previous['run_command_enabled'] ?? false)) {
            return true;
        }
        $oldAllow = $previous['run_command_allowlist_sha256'] ?? [];
        $newAllow = $new['run_command_allowlist_sha256'] ?? [];
        if ($oldAllow === []) {
            return false; // already allow-all: nothing to widen
        }
        if ($newAllow === []) {
            return true; // allowlist removed
        }

        return array_diff($newAllow, $oldAllow) !== [];
    }

    private function activate(AgentPolicy $policy, ?User $by, ?string $note): void
    {
        DB::transaction(function () use ($policy, $by, $note): void {
            AgentPolicy::query()
                ->where('scope_type', $policy->scope_type)->where('scope_id', $policy->scope_id)
                ->where('status', 'active')->where('id', '!=', $policy->id)
                ->update(['status' => 'superseded']);
            $policy->forceFill(['status' => 'active', 'decided_by' => $by?->id, 'decided_at' => now(), 'decision_note' => $note])->save();
        });
        $this->audit->log('agent_policy.activated', 'agent_policy', $policy->id, null, ['requires_approval' => $policy->requires_approval, 'note' => $note], $by?->id);
    }

    /**
     * @param  mixed  $value  array or newline/comma separated string
     * @return array<int,string>
     */
    private function lines(mixed $value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[\s,;]+/', $value) ?: [];
        }

        return array_values(array_filter(array_map(fn ($v) => trim((string) $v), (array) $value), fn ($v) => $v !== ''));
    }

    private function normalizeOrigin(string $origin): string
    {
        $parts = parse_url(trim($origin));
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')) {
            throw new InvalidArgumentException("Download origin must look like https://host[:port] (no path, credentials or query): \"{$origin}\"");
        }
        $port = isset($parts['port']) && (int) $parts['port'] !== 443 ? ':'.(int) $parts['port'] : '';

        $host = strtolower(trim((string) $parts['host'], '[]'));

        return 'https://'.(str_contains($host, ':') ? '['.$host.']' : $host).$port;
    }

    private function optionalInt(mixed $value, int $min, int $max, string $label): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value) || (int) $value < $min || (int) $value > $max) {
            throw new InvalidArgumentException("{$label} must be between {$min} and {$max}.");
        }

        return (int) $value;
    }
}
