<?php

namespace App\Services\Policies;

use App\Exceptions\PrivilegedExecutionException;
use App\Models\PolicyRule;
use App\Models\PolicyVersion;
use App\Services\AuditLogger;
use App\Services\Identity\DirectoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * DMS policies for people: a policy version assigned to a directory group or a person (user_policy_assignments). Its per-user
 * registry rules (HKCU) follow those people to every managed PC they sign in to.
 *
 * How it reaches a PC: the agent reports the domain accounts signed in (POST /device/signed-in-users, names only). The account
 * name (DOMAIN\sAMAccountName) is matched to a directory person (the AD account DMS manages for them, or the same user name), their
 * groups (nested too) give the assigned versions, and an apply_policy job with user_scope = those accounts is queued for the PC. The
 * agent applies the rules only to those people's registry hives and refuses any rule that is not a per-user registry rule. When
 * nobody it is for is signed in any more, the version is no longer listed for the PC and the agent stops checking it.
 *
 * Only versions whose every rule is an HKCU registry rule can be assigned to people (assertAssignable).
 */
class UserPolicyDelivery
{
    public const TARGET_TYPES = ['directory_group', 'directory_user'];

    public const MAX_ACCOUNTS = 50;

    public function __construct(private readonly DirectoryService $directory, private readonly AuditLogger $audit)
    {
    }

    /** Refuses a version that has anything but per-user registry rules. */
    public function assertAssignable(PolicyVersion $version): void
    {
        $rules = PolicyRule::query()->where('policy_version_id', $version->id)->get();
        if ($rules->isEmpty()) {
            throw new \RuntimeException('This version has no rules.');
        }
        foreach ($rules as $rule) {
            $config = is_array($rule->rule_config) ? $rule->rule_config : [];
            $sig = strtolower((string) $rule->rule_type) === 'registry'
                ? RegistrySignature::normalize((string) ($config['path'] ?? ''), (string) ($config['name'] ?? ''))
                : null;
            if ($sig === null || $sig['hive'] !== 'HKCU') {
                throw new \RuntimeException('Only versions with per-user registry rules (HKCU) can follow people. Assign the other rules to devices, groups or an OU.');
            }
        }
    }

    /**
     * Stores the accounts a PC reported and queues the per-person policies that changed for it.
     *
     * @param  list<string>  $accounts  DOMAIN\user
     * @return array{queued:int,removed:int,matched_people:int}
     */
    public function report(string $deviceId, array $accounts): array
    {
        $accounts = self::cleanAccounts($accounts);
        DB::table('device_signed_in_accounts')->updateOrInsert(['device_id' => $deviceId], [
            'accounts' => json_encode($accounts), 'reported_at' => now(), 'updated_at' => now(), 'created_at' => now(),
        ]);

        return $this->syncDevice($deviceId, $accounts);
    }

    /**
     * Brings the per-person policies of a PC in line with the accounts signed in there.
     *
     * @param  list<string>|null  $accounts  null: the last reported list
     * @return array{queued:int,removed:int,matched_people:int}
     */
    public function syncDevice(string $deviceId, ?array $accounts = null): array
    {
        if ($accounts === null) {
            $stored = DB::table('device_signed_in_accounts')->where('device_id', $deviceId)->value('accounts');
            $accounts = self::cleanAccounts((array) (json_decode((string) $stored, true) ?: []));
        }

        [$wanted, $matched] = $this->versionsFor($accounts);
        $current = DB::table('device_user_policy_deliveries')->where('device_id', $deviceId)->get()->keyBy('policy_version_id');
        $queued = 0;
        $removed = 0;

        foreach ($current as $versionId => $row) {
            if (! isset($wanted[$versionId])) {
                DB::table('device_user_policy_deliveries')->where('id', $row->id)->delete();
                $removed++;
            }
        }

        foreach ($wanted as $versionId => $forAccounts) {
            sort($forAccounts);
            $row = $current[$versionId] ?? null;
            if ($row !== null && self::sameAccounts((array) json_decode((string) $row->accounts, true), $forAccounts)) {
                continue;
            }
            $version = PolicyVersion::query()->find($versionId);
            if ($version === null) {
                continue;
            }
            try {
                $jobId = app(PolicyDispatchService::class)->queueApplyPolicyJob($version, 'device', $deviceId, null, false, [
                    'user_scope' => ['accounts' => $forAccounts],
                ]);
            } catch (PrivilegedExecutionException) {
                continue; // cannot happen for HKCU-only versions; never sent unapproved
            }
            DB::table('device_user_policy_deliveries')->updateOrInsert(['device_id' => $deviceId, 'policy_version_id' => $versionId], [
                'id' => $row->id ?? (string) Str::uuid(), 'accounts' => json_encode($forAccounts), 'job_id' => $jobId,
                'delivered_at' => now(), 'updated_at' => now(), 'created_at' => $row->created_at ?? now(),
            ]);
            $queued++;
        }

        if ($queued > 0 || $removed > 0) {
            $this->audit->log('policy.user_scope.delivered', 'device', $deviceId, null, ['queued' => $queued, 'removed' => $removed, 'people' => $matched], null, $deviceId);
        }

        return ['queued' => $queued, 'removed' => $removed, 'matched_people' => $matched];
    }

    /** Syncs every PC that has a delivery of the version or someone signed in (after an assignment changed). */
    public function syncVersion(string $versionId): int
    {
        $devices = DB::table('device_signed_in_accounts')->pluck('device_id')
            ->merge(DB::table('device_user_policy_deliveries')->where('policy_version_id', $versionId)->pluck('device_id'))
            ->unique();
        $queued = 0;
        foreach ($devices as $deviceId) {
            $queued += $this->syncDevice((string) $deviceId)['queued'];
        }

        return $queued;
    }

    /** Version ids delivered to a PC as per-person policies (listed to the agent with its device policies). */
    public function deliveredVersionIds(string $deviceId): array
    {
        return DB::table('device_user_policy_deliveries')->where('device_id', $deviceId)->pluck('policy_version_id')->map(fn ($id) => (string) $id)->all();
    }

    /**
     * Active versions assigned to the people behind the accounts, with the accounts each one is for.
     *
     * @param  list<string>  $accounts
     * @return array{0: array<string, list<string>>, 1: int}
     */
    public function versionsFor(array $accounts): array
    {
        $wanted = [];
        $matched = 0;
        foreach ($accounts as $account) {
            $userIds = $this->peopleOf($account);
            if ($userIds === []) {
                continue;
            }
            $matched++;
            $groupIds = [];
            foreach ($userIds as $userId) {
                $groupIds = array_merge($groupIds, $this->directory->groupsOfMember('user', $userId));
            }
            $versionIds = DB::table('user_policy_assignments')
                ->where(function ($q) use ($userIds, $groupIds) {
                    $q->where(fn ($u) => $u->where('target_type', 'directory_user')->whereIn('target_id', $userIds));
                    if ($groupIds !== []) {
                        $q->orWhere(fn ($g) => $g->where('target_type', 'directory_group')->whereIn('target_id', array_values(array_unique($groupIds))));
                    }
                })
                ->pluck('policy_version_id')->unique();
            $active = PolicyVersion::query()->whereIn('id', $versionIds)->where('status', 'active')->pluck('id');
            foreach ($active as $versionId) {
                $wanted[(string) $versionId][] = $account;
            }
        }
        foreach ($wanted as $id => $list) {
            $wanted[$id] = array_values(array_unique($list));
        }

        return [$wanted, $matched];
    }

    /**
     * Directory people for DOMAIN\user: the person whose DMS-managed AD account has that sAMAccountName, else active people with that
     * user name. Disabled or deleted people get nothing.
     *
     * @return list<string>
     */
    private function peopleOf(string $account): array
    {
        $sam = Str::after($account, '\\');
        $ids = DB::table('directory_ad_accounts')->whereRaw('LOWER(sam_account_name) = ?', [mb_strtolower($sam)])
            ->whereNotNull('directory_user_id')->pluck('directory_user_id')->map(fn ($id) => (string) $id)->all();
        if ($ids === []) {
            $ids = DB::table('directory_users')->whereRaw('LOWER(username) = ?', [mb_strtolower($sam)])->pluck('id')->map(fn ($id) => (string) $id)->all();
        }

        return DB::table('directory_users')->whereIn('id', $ids)->where('state', 'active')->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    /** Account names compare case-insensitively (Windows does). */
    private static function sameAccounts(array $a, array $b): bool
    {
        $norm = function (array $list): array {
            $list = array_map(fn ($x) => mb_strtolower((string) $x), $list);
            sort($list);

            return $list;
        };

        return $norm($a) === $norm($b);
    }

    /**
     * DOMAIN\user names only, de-duplicated (case-insensitive), at most MAX_ACCOUNTS.
     *
     * @param  array<int,mixed>  $accounts
     * @return list<string>
     */
    public static function cleanAccounts(array $accounts): array
    {
        $out = [];
        foreach ($accounts as $account) {
            if (! is_string($account) || preg_match('/^[^\\\\\/:*?"<>|\s][^\\\\\/:*?"<>|]{0,63}\\\\[^\\\\\/:*?"<>|@\s][^\\\\\/:*?"<>|@]{0,103}$/u', $account) !== 1) {
                continue;
            }
            $out[mb_strtolower($account)] = $account;
            if (count($out) >= self::MAX_ACCOUNTS) {
                break;
            }
        }
        $out = array_values($out);
        sort($out);

        return $out;
    }
}
