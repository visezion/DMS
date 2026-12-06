<?php

namespace App\Services\GroupPolicy;

use App\Models\GroupPolicy\GpoSettingsCache;
use App\Models\PolicyRule;
use App\Services\Policies\RegistrySignature;
use Illuminate\Support\Facades\DB;

/**
 * Finds registry values that both a DMS policy and a GPO set. Windows reapplies Group Policy about every 90 minutes and at
 * every start, so two different values keep overwriting each other. Uses the GPO settings DMS last read (gpo_settings) and
 * the rules of ACTIVE DMS policy versions (registry rules, baseline registry values and baseline remediation rules).
 *
 * Each conflict says whether it is real now (scope): overlap = the GPO reaches computers the DMS policy is assigned to (how many);
 * no_overlap = they set the same value but on different PCs today; user = a user-side (HKCU) setting, which follows the OU of the
 * person, so the PCs cannot tell; unknown = the domain could not be read.
 */
class GpoConflictDetector
{
    public const SAME_VALUE = 'same_value';
    public const DIFFERENT_VALUE = 'different_value';
    public const HIVE_MISMATCH = 'hive_mismatch';
    public const SCOPE_OVERLAP = 'overlap';
    public const SCOPE_NONE = 'no_overlap';
    public const SCOPE_USER = 'user';
    public const SCOPE_UNKNOWN = 'unknown';

    public function __construct(private readonly ?GpoScope $gpoScope = null, private readonly ?\App\Services\Policies\PolicyScope $policyScope = null)
    {
    }

    /** @return list<array<string,mixed>> */
    public function forGpo(string $guid): array
    {
        $guid = GpoRules::normalizeGuid($guid);
        $cache = $guid === null ? null : GpoSettingsCache::query()->where('gpo_guid', $guid)->first();
        if ($cache === null) {
            return [];
        }

        return $this->compare([$guid => $cache->entries], $this->dmsValues());
    }

    /** @return list<array<string,mixed>> */
    public function forPolicy(string $policyId): array
    {
        $dms = array_values(array_filter($this->dmsValues(), fn (array $v) => $v['policy_id'] === $policyId));
        if ($dms === []) {
            return [];
        }
        $gpos = GpoSettingsCache::query()->get(['gpo_guid', 'entries'])->mapWithKeys(fn ($c) => [$c->gpo_guid => $c->entries])->all();

        return $this->compare($gpos, $dms);
    }

    /** Number of conflicts per GPO GUID (for the list). @return array<string,int> */
    public function countsByGpo(): array
    {
        $dms = $this->dmsValues();
        if ($dms === []) {
            return [];
        }
        $out = [];
        foreach (GpoSettingsCache::query()->get(['gpo_guid', 'entries']) as $cache) {
            $n = count(array_filter($this->compare([$cache->gpo_guid => $cache->entries], $dms), fn ($c) => $c['kind'] !== self::SAME_VALUE && $c['scope'] !== self::SCOPE_NONE));
            if ($n > 0) {
                $out[$cache->gpo_guid] = $n;
            }
        }

        return $out;
    }

    /**
     * @param  array<string,array<int,array<string,mixed>>>  $gpos  guid => cached entries
     * @param  list<array<string,mixed>>  $dms
     * @return list<array<string,mixed>>
     */
    private function compare(array $gpos, array $dms): array
    {
        $byLoose = [];
        foreach ($dms as $value) {
            $byLoose[$value['sig']['loose']][] = $value;
        }
        $out = [];
        foreach ($gpos as $guid => $entries) {
            foreach ((array) $entries as $row) {
                $entry = GpoRegistryEntry::fromArray((array) $row);
                $sig = RegistrySignature::fromGpo($entry);
                if ($sig === null || str_starts_with($entry->valuename, '**')) {
                    continue;
                }
                foreach ($byLoose[$sig['loose']] ?? [] as $value) {
                    $sameHive = $value['sig']['full'] === $sig['full'];
                    $kind = ! $sameHive ? self::HIVE_MISMATCH
                        : ($value['ensure'] !== 'absent' && (string) $value['value'] === (string) (is_array($entry->data) ? json_encode($entry->data) : $entry->data) ? self::SAME_VALUE : self::DIFFERENT_VALUE);
                    $out[] = [
                        'kind' => $kind,
                        'gpo_guid' => $guid,
                        'policy_id' => $value['policy_id'],
                        'policy_name' => $value['policy_name'],
                        'assignments' => $value['assignments'],
                        'gpo_path' => $entry->hive().'\\'.$entry->keyname,
                        'dms_path' => $value['path'],
                        'name' => $entry->valuename,
                        'gpo_value' => is_array($entry->data) ? json_encode($entry->data) : (string) $entry->data,
                        'dms_value' => $value['ensure'] === 'absent' ? '(deleted by DMS)' : (string) $value['value'],
                    ] + $this->scopeOf($guid, $value['policy_id'], $entry->hive());
                }
            }
        }

        return $out;
    }

    /**
     * Whether the GPO and the DMS policy reach the same computers now.
     *
     * @return array{scope:string,overlap:int}
     */
    private function scopeOf(string $guid, string $policyId, string $hive): array
    {
        if (strtoupper($hive) === 'HKCU' || strtoupper($hive) === 'HKEY_CURRENT_USER') {
            return ['scope' => self::SCOPE_USER, 'overlap' => 0];
        }
        $gpoComputers = ($this->gpoScope ?? app(GpoScope::class))->computers($guid);
        if ($gpoComputers === null) {
            return ['scope' => self::SCOPE_UNKNOWN, 'overlap' => 0];
        }
        $overlap = count(array_intersect_key($gpoComputers, ($this->policyScope ?? app(\App\Services\Policies\PolicyScope::class))->hostnames($policyId)));

        return ['scope' => $overlap > 0 ? self::SCOPE_OVERLAP : self::SCOPE_NONE, 'overlap' => $overlap];
    }

    /**
     * Registry values set by active DMS policy versions.
     *
     * @return list<array{policy_id:string,policy_name:string,assignments:int,path:string,name:string,value:mixed,ensure:string,sig:array}>
     */
    public function dmsValues(): array
    {
        $versions = DB::table('policy_versions as v')
            ->join('policies as p', 'p.id', '=', 'v.policy_id')
            ->where('v.status', 'active')
            ->get(['v.id as version_id', 'p.id as policy_id', 'p.name as policy_name'])
            ->keyBy('version_id');
        if ($versions->isEmpty()) {
            return [];
        }
        $assignments = DB::table('policy_assignments')->whereIn('policy_version_id', $versions->keys()->all())
            ->selectRaw('policy_version_id, count(*) as n')->groupBy('policy_version_id')->pluck('n', 'policy_version_id');

        $out = [];
        $add = function (object $version, array $config) use (&$out, $assignments): void {
            $sig = RegistrySignature::normalize((string) ($config['path'] ?? ''), (string) ($config['name'] ?? ''));
            if ($sig === null) {
                return;
            }
            $out[] = [
                'policy_id' => (string) $version->policy_id, 'policy_name' => (string) $version->policy_name,
                'assignments' => (int) ($assignments[$version->version_id] ?? 0),
                'path' => (string) $config['path'], 'name' => (string) $config['name'], 'value' => $config['value'] ?? null,
                'ensure' => strtolower((string) ($config['ensure'] ?? 'present')), 'sig' => $sig,
            ];
        };
        foreach (PolicyRule::query()->whereIn('policy_version_id', $versions->keys()->all())->whereIn('rule_type', ['registry', 'baseline_profile'])->get(['policy_version_id', 'rule_type', 'rule_config']) as $rule) {
            $version = $versions[$rule->policy_version_id];
            $config = (array) $rule->rule_config;
            if ($rule->rule_type === 'registry') {
                $add($version, $config);
                continue;
            }
            foreach ((array) ($config['registry_values'] ?? []) as $value) {
                is_array($value) && $add($version, $value);
            }
            foreach ((array) ($config['remediation_rules'] ?? []) as $remediation) {
                if (is_array($remediation) && strtolower((string) ($remediation['type'] ?? '')) === 'registry') {
                    $add($version, (array) ($remediation['config'] ?? []));
                }
            }
        }

        return $out;
    }
}
