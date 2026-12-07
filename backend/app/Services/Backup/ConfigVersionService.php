<?php

namespace App\Services\Backup;

use App\Integrations\ConnectorRegistry;
use App\Models\AgentPolicy;
use App\Models\Backup\ConfigVersion;
use App\Models\ConnectorInstance;
use App\Models\Policy;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Models\User;
use App\Services\AgentPolicy\AgentPolicyService;
use App\Services\AuditLogger;
use App\Services\Integrations\ConnectorManager;
use App\Services\Lockdown\LockdownPolicyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Immutable history of the configuration that decides how the fleet behaves: policies, protection policies, application-control (lockdown)
 * policies, agent policies and integration settings. A snapshot is taken whenever the configuration changes (model observers, see
 * BackupServiceProvider); identical content is never stored twice. Secrets are never part of a snapshot.
 *
 * Roll back = apply an old snapshot as a NEW change, through the owning module, so its approvals and audit still apply:
 *   policy / protection policy  a new DRAFT version with the old rules (publishing it is the normal Policies flow)
 *   lockdown                    LockdownPolicyService::restoreConfig (the controller asks for the admin's password first; an enforcing configuration is approved in the same step, in the admin's name)
 *   agent policy                AgentPolicyService::propose (widening run_command asks for the admin's password)
 *   integration                 ConnectorManager::update with the old non-secret settings (stored secrets stay as they are)
 */
class ConfigVersionService
{
    public const TYPES = [
        'policy' => 'Policy', 'protection_policy' => 'Protection policy', 'lockdown' => 'Application control', 'agent_policy' => 'Agent policy', 'integration' => 'Integration',
    ];

    /** Set while a rollback is being applied, so the observers do not record it a second time as an ordinary change. */
    public static bool $suppress = false;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ConnectorRegistry $registry,
    ) {
    }

    // -------------------------------------------------------------------------------------------- capture

    public function capturePolicy(string $policyId): ?ConfigVersion
    {
        if (self::$suppress) {
            return null;
        }
        $policy = Policy::query()->withoutGlobalScopes()->find($policyId);
        if (! $policy) {
            return null;
        }
        $version = PolicyVersion::query()->withoutGlobalScopes()->where('policy_id', $policy->id)->orderByDesc('version_number')->first();
        $rules = $version ? PolicyRule::query()->withoutGlobalScopes()->where('policy_version_id', $version->id)->orderBy('order_index')->get() : collect();
        $types = $rules->pluck('rule_type')->all();
        $type = in_array('app_control', $types, true) || in_array('device_control', $types, true) ? 'lockdown' : (in_array('workstation_protection', $types, true) ? 'protection_policy' : 'policy');

        return $this->record($type, $policy->id, (string) $policy->name, $policy->tenant_id, [
            'policy' => ['name' => $policy->name, 'slug' => $policy->slug, 'category' => $policy->category, 'status' => $policy->status],
            'version' => $version ? ['number' => (int) $version->version_number, 'status' => $version->status] : null,
            'rules' => $rules->map(fn ($r) => ['order_index' => (int) $r->order_index, 'rule_type' => $r->rule_type, 'enforce' => (bool) $r->enforce, 'config' => $r->rule_config])->values()->all(),
        ]);
    }

    public function captureAgentPolicy(AgentPolicy $p): ?ConfigVersion
    {
        if (self::$suppress || $p->status !== 'active') {
            return null;
        }

        return $this->record('agent_policy', $p->scope_type.':'.$p->scope_id, 'Agent policy ('.$p->scope_type.')', $p->tenant_id, ['scope_type' => $p->scope_type, 'scope_id' => $p->scope_id, 'settings' => $p->settings], null, $p->decided_by ?? $p->requested_by);
    }

    public function captureIntegration(ConnectorInstance $i): ?ConfigVersion
    {
        if (self::$suppress || ! $this->registry->has((string) $i->connector)) {
            return null;
        }
        $secret = array_flip($this->registry->manifest($i->connector)->secretFields());

        return $this->record('integration', $i->id, (string) $i->name, $i->tenant_id, ['connector' => $i->connector, 'name' => $i->name, 'enabled' => (bool) $i->enabled, 'config' => array_diff_key((array) $i->config, $secret)]);
    }

    /**
     * @param  array<string,mixed>  $snapshot
     */
    public function record(string $type, string $entityId, string $label, ?string $tenantId, array $snapshot, ?string $source = null, ?int $userId = null, ?string $note = null, ?string $rolledFrom = null): ?ConfigVersion
    {
        try {
            $hash = hash('sha256', json_encode($this->sortKeys($snapshot), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $latest = ConfigVersion::query()->withoutGlobalScopes()->where('entity_id', $entityId)->orderByDesc('version')->first(); // one history per entity, even when a policy later becomes a protection or lockdown policy
            if ($latest && $latest->snapshot_sha256 === $hash) {
                return null;
            }

            return ConfigVersion::query()->create([
                'tenant_id' => $tenantId, 'entity_type' => $type, 'entity_id' => $entityId, 'label' => mb_substr($label, 0, 190), 'version' => ($latest?->version ?? 0) + 1,
                'snapshot' => $snapshot, 'snapshot_sha256' => $hash, 'source' => $source ?? ($latest ? 'change' : 'baseline'), 'rolled_back_from' => $rolledFrom,
                'changed_by' => $userId ?? auth()->id(), 'note' => $note,
            ]);
        } catch (Throwable $e) {
            report($e); // history must never break the change it records

            return null;
        }
    }

    // -------------------------------------------------------------------------------------------- diff

    /**
     * @param  array<string,mixed>  $old
     * @param  array<string,mixed>  $new
     * @return list<array{path:string,change:string,old:mixed,new:mixed}>
     */
    public function diff(array $old, array $new): array
    {
        $a = $this->flatten($old);
        $b = $this->flatten($new);
        $out = [];
        foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $path) {
            $inA = array_key_exists($path, $a);
            $inB = array_key_exists($path, $b);
            if ($inA && $inB && $a[$path] === $b[$path]) {
                continue;
            }
            $out[] = ['path' => (string) $path, 'change' => ! $inA ? 'added' : (! $inB ? 'removed' : 'changed'), 'old' => $a[$path] ?? null, 'new' => $b[$path] ?? null];
        }
        usort($out, fn ($x, $y) => strcmp($x['path'], $y['path']));

        return $out;
    }

    // -------------------------------------------------------------------------------------------- rollback

    /**
     * @return array{status:string,message:string,new_version:?ConfigVersion}
     */
    public function rollback(ConfigVersion $target, User $actor, mixed $password = null): array
    {
        $required = 'policies.write';
        if ($target->entity_type === 'integration') {
            $required = 'settings.manage';
        }
        if (! $actor->hasPermission('config.history.rollback') || ! $actor->hasPermission($required)) {
            throw new InvalidArgumentException('Rolling back needs the config.history.rollback and '.$required.' permissions.');
        }
        $snap = (array) $target->snapshot;
        // Agent policy: widening run_command asks for the admin's own password first, outside the transaction (a denial stays audited).
        $passwordChecked = false;
        if ($target->entity_type === 'agent_policy') {
            $agentPolicies = app(AgentPolicyService::class);
            if ($agentPolicies->needsConfirmation((string) $snap['scope_type'], (string) $snap['scope_id'], (array) $snap['settings'])) {
                $agentPolicies->confirm($actor, $password, (string) $snap['scope_type'], (string) $snap['scope_id']);
                $passwordChecked = true;
            }
        }
        self::$suppress = true;
        try {
            $result = DB::transaction(fn () => match ($target->entity_type) {
                'policy', 'protection_policy', 'lockdown' => collect((array) ($snap['rules'] ?? []))->contains(fn ($r) => ($r['rule_type'] ?? '') === 'app_control')
                    ? $this->rollbackLockdown($target, $snap, $actor)
                    : $this->rollbackPolicy($target, $snap, $actor),
                'agent_policy' => $this->rollbackAgentPolicy($target, $snap, $actor, $password, $passwordChecked),
                'integration' => $this->rollbackIntegration($target, $snap, $actor),
                default => throw new InvalidArgumentException('This configuration type cannot be rolled back.'),
            });
        } finally {
            self::$suppress = false;
        }
        $this->audit->log('config.rollback', $target->entity_type, $target->entity_id, null, ['to_version' => $target->version, 'status' => $result['status']], $actor->id);

        // Record what is now current (a pending approval leaves the live configuration unchanged, so nothing new is recorded then).
        $new = null;
        if ($result['status'] === 'applied') {
            $new = $this->recordCurrent($target, $actor, $target->id);
        }

        return $result + ['new_version' => $new];
    }

    /** @return array{status:string,message:string} */
    private function rollbackPolicy(ConfigVersion $target, array $snap, User $actor): array
    {
        $policy = Policy::query()->findOrFail($target->entity_id);
        $next = (int) PolicyVersion::query()->where('policy_id', $policy->id)->max('version_number') + 1;
        $version = PolicyVersion::query()->create(['id' => (string) Str::uuid(), 'policy_id' => $policy->id, 'version_number' => $next, 'status' => 'draft', 'created_by' => $actor->id]);
        foreach ((array) ($snap['rules'] ?? []) as $r) {
            PolicyRule::query()->create(['id' => (string) Str::uuid(), 'policy_version_id' => $version->id, 'order_index' => (int) ($r['order_index'] ?? 0), 'rule_type' => (string) $r['rule_type'], 'rule_config' => (array) ($r['config'] ?? []), 'enforce' => (bool) ($r['enforce'] ?? true)]);
        }

        return ['status' => 'applied', 'message' => "Created draft version $next of \"{$policy->name}\" with the rules of configuration version {$target->version}. Publish it from Policies to roll it out (the normal publishing rules and approvals apply)."];
    }

    /** @return array{status:string,message:string} */
    private function rollbackLockdown(ConfigVersion $target, array $snap, User $actor): array
    {
        $policy = Policy::query()->findOrFail($target->entity_id);
        $rule = collect((array) ($snap['rules'] ?? []))->firstWhere('rule_type', 'app_control');
        if (! $rule) {
            throw new InvalidArgumentException('This version has no application-control rule that can be restored.');
        }
        app(LockdownPolicyService::class)->restoreConfig($policy, (array) $rule['config'], $actor, 'human', 'Rollback to configuration version '.$target->version, true);

        return ['status' => 'applied', 'message' => 'The earlier application-control configuration was published as a new revision.'];
    }

    /** True when rolling this version back restores an application-control (lockdown) configuration; the controller asks for the password first. */
    public function isLockdownRestore(ConfigVersion $target): bool
    {
        return in_array($target->entity_type, ['policy', 'protection_policy', 'lockdown'], true)
            && collect((array) (((array) $target->snapshot)['rules'] ?? []))->contains(fn ($r) => ($r['rule_type'] ?? '') === 'app_control');
    }

    /** @return array{status:string,message:string} */
    private function rollbackAgentPolicy(ConfigVersion $target, array $snap, User $actor, mixed $password = null, bool $passwordChecked = false): array
    {
        // Widening run_command asks for the admin's own password (a wrong one throws a ValidationException before anything changes).
        $p = app(AgentPolicyService::class)->propose((string) $snap['scope_type'], (string) $snap['scope_id'], (array) $snap['settings'], $actor, $password, $passwordChecked);

        return $p->status === 'active'
            ? ['status' => 'applied', 'message' => 'The earlier agent policy was activated as a new definition.']
            : ['status' => 'approval_requested', 'message' => 'That agent policy is waiting for confirmation with a password.'];
    }

    /** @return array{status:string,message:string} */
    private function rollbackIntegration(ConfigVersion $target, array $snap, User $actor): array
    {
        $instance = ConnectorInstance::query()->findOrFail($target->entity_id);
        app(ConnectorManager::class)->update($instance, (string) ($snap['name'] ?? $instance->name), (array) ($snap['config'] ?? []), $actor->id);
        if (array_key_exists('enabled', $snap) && (bool) $snap['enabled'] !== (bool) $instance->enabled) {
            app(ConnectorManager::class)->setEnabled($instance, (bool) $snap['enabled'], $actor->id);
        }

        return ['status' => 'applied', 'message' => 'Integration settings restored. Stored secrets were not changed: check the connection with Test.'];
    }

    private function recordCurrent(ConfigVersion $target, User $actor, string $fromId): ?ConfigVersion
    {
        $note = 'Rolled back to version '.$target->version;
        switch ($target->entity_type) {
            case 'policy': case 'protection_policy': case 'lockdown':
                $policy = Policy::query()->withoutGlobalScopes()->find($target->entity_id);
                $version = PolicyVersion::query()->withoutGlobalScopes()->where('policy_id', $target->entity_id)->orderByDesc('version_number')->first();
                $rules = $version ? PolicyRule::query()->withoutGlobalScopes()->where('policy_version_id', $version->id)->orderBy('order_index')->get() : collect();
                if (! $policy) {
                    return null;
                }

                return $this->record($target->entity_type, $policy->id, (string) $policy->name, $policy->tenant_id, [
                    'policy' => ['name' => $policy->name, 'slug' => $policy->slug, 'category' => $policy->category, 'status' => $policy->status],
                    'version' => $version ? ['number' => (int) $version->version_number, 'status' => $version->status] : null,
                    'rules' => $rules->map(fn ($r) => ['order_index' => (int) $r->order_index, 'rule_type' => $r->rule_type, 'enforce' => (bool) $r->enforce, 'config' => $r->rule_config])->values()->all(),
                ], 'rollback', $actor->id, $note, $fromId);
            case 'agent_policy':
                $p = app(AgentPolicyService::class)->activeFor((string) $target->snapshot['scope_type'], (string) $target->snapshot['scope_id']);

                return $p ? $this->record('agent_policy', $target->entity_id, $target->label ?? 'Agent policy', $p->tenant_id, ['scope_type' => $p->scope_type, 'scope_id' => $p->scope_id, 'settings' => $p->settings], 'rollback', $actor->id, $note, $fromId) : null;
            case 'integration':
                $i = ConnectorInstance::query()->withoutGlobalScopes()->find($target->entity_id);
                $secret = $i ? array_flip($this->registry->manifest($i->connector)->secretFields()) : [];

                return $i ? $this->record('integration', $i->id, (string) $i->name, $i->tenant_id, ['connector' => $i->connector, 'name' => $i->name, 'enabled' => (bool) $i->enabled, 'config' => array_diff_key((array) $i->config, $secret)], 'rollback', $actor->id, $note, $fromId) : null;
        }

        return null;
    }

    // -------------------------------------------------------------------------------------------- helpers

    /** @param mixed $v @return mixed */
    private function sortKeys($v)
    {
        if (! is_array($v)) {
            return $v;
        }
        $v = array_map(fn ($x) => $this->sortKeys($x), $v);
        if (array_keys($v) !== range(0, count($v) - 1)) {
            ksort($v);
        }

        return $v;
    }

    /** @param array<string,mixed> $a @return array<string,mixed> */
    private function flatten(array $a, string $prefix = ''): array
    {
        $out = [];
        foreach ($a as $k => $v) {
            $key = $prefix === '' ? (string) $k : $prefix.'.'.$k;
            if (is_array($v) && $v !== []) {
                $out += $this->flatten($v, $key);
            } else {
                $out[$key] = $v;
            }
        }

        return $out;
    }
}
