<?php

namespace App\Services\Identity\Lifecycle;

use App\Models\ConnectorInstance;
use App\Models\ControlPlaneSetting;
use App\Models\Device;
use App\Models\Identity\DirectoryAdAccount;
use App\Models\Identity\DirectoryUser;
use App\Models\Identity\IdentityLogonEvent;
use App\Services\AuditLogger;
use App\Services\Identity\Logon\LogonSettings;
use App\Services\Identity\Roles\RolePlacement;
use App\Services\Identity\Sync\LdapSyncService;
use App\Services\Integrations\ConnectorManager;
use App\Services\Protection\CommandSubmission;
use App\Services\Protection\ProtectionActionCatalog;
use App\Services\Protection\ProtectionCommandService;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Keeps the Samba AD accounts of the managed OU in line with the people DMS reads from OpenLDAP, so that losing access in OpenLDAP
 * also ends access through every Windows path (standard tile, cached-in-AD password, Remote Desktop, file shares, Kerberos):
 *
 *  - disabled / deleted / suspended in OpenLDAP  -> the AD account is disabled, its marker set to dms-off:<time> (optionally
 *    moved to a quarantine OU inside the managed OU), and the person's recent DMS sign-in sessions are logged off;
 *  - active again                                -> an account DMS disabled is enabled again (moved back); the marker forces a
 *    fresh password alignment at the next DMS sign-in;
 *  - deleted for N days (only when configured)   -> the AD account DMS disabled is deleted (never files or profiles);
 *  - DMS-aligned account no person matches       -> orphan: reported, optionally disabled after a grace period;
 *  - role rules (App\Services\Identity\Roles)    -> enabled accounts are moved to the OU and put into the DMS groups the rules
 *    give (RolePlacement), with their own safety limit.
 *
 * Accounts disabled by someone else are never enabled. Matching is by objectGUID once linked (directory_ad_accounts), else by the
 * mapped sAMAccountName. Safety: nothing runs on a failed or stale OpenLDAP sync, and a run that would disable more than the
 * configured share of accounts stops unless forced. The account DMS binds with is the lifecycle account of the Samba AD
 * connection (falls back to the sign-in account).
 */
class AdAccountLifecycleService
{
    public const MARKER_OFF = 'dms-off:';
    public const MARKER_REENABLED = 'dms-pwd:reenabled';
    /** First agent version whose power_action logoff honours "user" (older agents would sign everybody out). */
    public const USER_LOGOFF_MIN_AGENT = '1.9.0';
    /** DMS sign-ins within this many hours count as a session that may still be open (a Kerberos ticket lives 10 hours). */
    private const SESSION_WINDOW_HOURS = 12;
    private const MAX_CHANGE_LINES = 200;

    public function __construct(
        private readonly LifecycleSettings $settings,
        private readonly LogonSettings $logon,
        private readonly ConnectorManager $connectors,
        private readonly AdAccountDirectory $directory,
        private readonly LdapSyncService $sync,
        private readonly ProtectionCommandService $protection,
        private readonly AuditLogger $audit,
        private readonly RolePlacement $placement,
    ) {
    }

    public function enabled(): bool
    {
        return $this->settings->all()['mode'] !== 'off';
    }

    /** True when the scheduled run is due (mode not off, interval passed since the last run). */
    public function due(): bool
    {
        $s = $this->settings->all();
        if ($s['mode'] === 'off') {
            return false;
        }
        $last = $this->lastReport();
        if ($last === null || empty($last['finished_at'])) {
            return true;
        }

        return now()->diffInMinutes(Carbon::parse($last['finished_at']), true) >= max(5, (int) $s['interval_minutes']);
    }

    /**
     * One reconciliation. In "report" mode, and for a preview, nothing changes in AD; the report says what would.
     *
     * @return array<string,mixed>
     */
    public function run(bool $preview = false, bool $force = false, ?int $actor = null): array
    {
        $s = $this->settings->all();
        $dryRun = $preview || $s['mode'] !== 'enforce';
        $report = $this->emptyReport($dryRun, $s['mode']);
        try {
            [$ldap, $samba] = $this->instances();
            $this->checkSync($ldap, (int) $s['max_sync_age_hours']);
            $context = $this->connectors->context($samba);
            $managed = trim((string) $context->config('managed_ou'));
            $marker = trim((string) $context->config('marker_attribute')) ?: 'adminDescription';
            if ($managed === '') {
                throw new LifecycleStopped('The Samba AD connection has no managed OU.');
            }
            $quarantine = $s['move_disabled'] ? ($s['quarantine_ou'] !== '' ? $s['quarantine_ou'] : 'OU=Disabled by DMS,'.$managed) : '';
            if ($quarantine !== '' && (! AdAccount::within($quarantine, $managed) || strcasecmp($quarantine, $managed) === 0)) {
                throw new LifecycleStopped('The quarantine OU must be inside the managed OU ('.$managed.'), so DMS sign-in still finds and refuses those accounts.');
            }

            $groupsOu = trim((string) $context->config('groups_ou')) ?: 'OU=DMS Groups,'.$managed;
            if (! AdAccount::within($groupsOu, $managed) || strcasecmp($groupsOu, $managed) === 0) {
                throw new LifecycleStopped('The OU for DMS groups must be inside the managed OU ('.$managed.').');
            }

            $this->directory->open($context);
            try {
                $accounts = $this->directory->accounts($managed, $marker);
                $plan = $this->plan($ldap, $samba, $accounts, $s, $report);
                $this->brake($plan, $accounts, $s, $force, $report);
                $skip = [];
                foreach ($plan as $p) {
                    $skip[strtolower($p['account']->guid)] = true;
                }
                // Role placement must never hold back disabling leavers: a failure while planning it stops only the placement.
                $placement = null;
                if ($report['aborted'] === null) {
                    try {
                        $placement = $this->placement->plan($samba, $this->directory, $accounts, $managed, $groupsOu, $quarantine, $skip, $report);
                        $this->placementBrake($placement, $accounts, $s, $force, $report);
                    } catch (Throwable $e) {
                        $placement = null;
                        $report['placement_aborted'] = 'Role rules could not be checked: '.$this->connectors->scrub($samba, $e->getMessage());
                    }
                }
                if (! $dryRun && $report['aborted'] === null) {
                    $this->apply($plan, $samba, $marker, $quarantine, $s, $report, $actor);
                    if ($placement !== null && $report['placement_aborted'] === null) {
                        $line = function (string $kind, string $sam, ?string $detail, ?string $error) use (&$report): void {
                            $this->count($report, $kind, $sam, $detail, $error);
                        };
                        $this->placement->apply($placement, $samba, $this->directory, $managed, $report, $line,
                            fn (string $message) => $this->connectors->scrub($samba, $message), $actor);
                    }
                }
            } finally {
                $this->directory->close();
            }
        } catch (LifecycleStopped $e) {
            $report['aborted'] = $e->getMessage();
        } catch (Throwable $e) {
            $report['aborted'] = isset($samba) ? $this->connectors->scrub($samba, $e->getMessage()) : $e->getMessage();
        }
        $this->finish($report, $preview, $actor);

        return $report;
    }

    /** @return array<string,mixed>|null */
    public function lastReport(bool $preview = false): ?array
    {
        $row = ControlPlaneSetting::query()->find($this->reportKey($preview));
        $value = is_array($row?->value) ? ($row->value['value'] ?? null) : null;

        return is_array($value) ? $value : null;
    }

    /**
     * The OpenLDAP and Samba AD connections Windows sign-in uses.
     *
     * @return array{0:ConnectorInstance,1:ConnectorInstance}
     */
    private function instances(): array
    {
        $s = $this->logon->all();
        $ldap = $s['ldap_connector_id'] !== '' ? ConnectorInstance::query()->where('connector', 'ldap')->find($s['ldap_connector_id']) : null;
        $samba = $s['samba_connector_id'] !== '' ? ConnectorInstance::query()->where('connector', 'samba_ad')->find($s['samba_connector_id']) : null;
        if ($ldap === null || $samba === null) {
            throw new LifecycleStopped('Choose the OpenLDAP and Samba AD connections in Windows sign-in > Settings first.');
        }
        if (! $samba->enabled) {
            throw new LifecycleStopped('The Samba AD connection is turned off.');
        }

        return [$ldap, $samba];
    }

    /** DMS acts only on fresh, complete data: the last real OpenLDAP sync must have finished without being stopped. */
    private function checkSync(ConnectorInstance $ldap, int $maxAgeHours): void
    {
        $last = $this->sync->lastReport($ldap);
        if ($last === null || empty($last['finished_at'])) {
            throw new LifecycleStopped('OpenLDAP has not been synced yet. Run a directory sync first; DMS changes AD accounts only from synced data.');
        }
        if ($last['aborted'] !== null) {
            throw new LifecycleStopped('The last OpenLDAP sync was stopped ('.$last['aborted'].'). Nothing was changed in AD.');
        }
        $age = now()->diffInHours(Carbon::parse($last['finished_at']), true);
        if ($age > $maxAgeHours) {
            throw new LifecycleStopped('The last OpenLDAP sync is '.(int) $age.' hours old (the limit is '.$maxAgeHours.'). Nothing was changed in AD.');
        }
    }

    /**
     * @param  list<AdAccount>  $accounts
     * @param  array<string,mixed>  $s
     * @param  array<string,mixed>  $report
     * @return list<array{op:string,account:AdAccount,link:DirectoryAdAccount|null,user:DirectoryUser|null,reason:string}>
     */
    private function plan(ConnectorInstance $ldap, ConnectorInstance $samba, array $accounts, array $s, array &$report): array
    {
        $byGuid = [];
        $bySam = [];
        foreach ($accounts as $a) {
            $byGuid[strtolower($a->guid)] = $a;
            $bySam[strtolower($a->sam)] = $a;
        }
        $links = DirectoryAdAccount::query()->where('connector_instance_id', $samba->id)->get()->keyBy(fn ($l) => strtolower($l->object_guid));
        $linkByUser = $links->filter(fn ($l) => $l->directory_user_id !== null)->keyBy('directory_user_id');
        $matched = [];
        $plan = [];
        $now = now();

        $users = DirectoryUser::query()->where('source', LdapSyncService::sourceFor($ldap))->get();
        foreach ($users as $user) {
            $link = $linkByUser->get($user->id);
            $account = $link !== null ? ($byGuid[strtolower($link->object_guid)] ?? null) : null;
            if ($account === null) {
                $sam = SamAccountName::map((string) $user->username);
                if ($sam === null) {
                    $report['accounts']['unmappable']++;
                    continue;
                }
                $account = $bySam[strtolower($sam)] ?? null;
            }
            if ($account === null) {
                if ($link !== null && $link->state !== 'missing' && $link->state !== 'deleted') {
                    $link->forceFill(['state' => 'missing'])->save();
                }
                $report['accounts']['no_ad_account']++;
                continue;
            }
            $matched[strtolower($account->guid)] = true;
            $link = $this->link($links, $samba, $account, $user->id, $now);
            $want = $user->state === 'active' ? 'enabled' : 'disabled';

            if ($want === 'disabled' && ! $account->disabled()) {
                $plan[] = ['op' => 'disable', 'account' => $account, 'link' => $link, 'user' => $user, 'reason' => (string) $user->state];
            } elseif ($want === 'enabled' && $account->disabled()) {
                if ($account->disabledByDms() && $s['reenable']) {
                    $plan[] = ['op' => 'enable', 'account' => $account, 'link' => $link, 'user' => $user, 'reason' => 'active'];
                } elseif (! $account->disabledByDms()) {
                    $this->count($report, 'disabled_elsewhere', $account->sam);
                }
            } elseif ($want === 'disabled' && $user->state === 'deleted' && (int) $s['delete_after_days'] > 0 && $account->disabledByDms()
                && $link->disabled_by_dms_at !== null && $link->disabled_by_dms_at->lte($now->copy()->subDays((int) $s['delete_after_days']))) {
                $plan[] = ['op' => 'delete', 'account' => $account, 'link' => $link, 'user' => $user, 'reason' => 'deleted'];
            } else {
                $report['accounts']['in_line']++;
            }
        }

        // Orphans: DMS-aligned accounts in the managed OU that no person from OpenLDAP matches.
        foreach ($accounts as $account) {
            if (isset($matched[strtolower($account->guid)]) || ! $account->alignedByDms()) {
                continue;
            }
            $link = $this->link($links, $samba, $account, null, $now);
            if ($link->orphan_since === null) {
                $link->forceFill(['orphan_since' => $now])->save();
            }
            if ($account->disabled()) {
                continue;
            }
            $report['accounts']['orphans']++;
            if ($s['orphan_action'] === 'disable' && $link->orphan_since->lte($now->copy()->subHours((int) $s['orphan_grace_hours']))) {
                $plan[] = ['op' => 'disable', 'account' => $account, 'link' => $link, 'user' => null, 'reason' => 'orphan'];
            } else {
                $this->count($report, 'orphan', $account->sam);
            }
        }
        $report['accounts']['total'] = count($accounts);

        return $plan;
    }

    /** Finds or creates the link row for the account and refreshes what AD says about it. */
    private function link($links, ConnectorInstance $samba, AdAccount $account, ?string $userId, Carbon $now): DirectoryAdAccount
    {
        $link = $links->get(strtolower($account->guid)) ?? new DirectoryAdAccount(['connector_instance_id' => $samba->id, 'object_guid' => strtolower($account->guid)]);
        $link->forceFill([
            'directory_user_id' => $userId ?? $link->directory_user_id,
            'sid' => $account->sid, 'dn' => $account->dn, 'sam_account_name' => $account->sam,
            'state' => $account->disabled() ? 'disabled' : 'enabled', 'last_seen_at' => $now,
            'orphan_since' => $userId !== null ? null : $link->orphan_since,
        ]);
        if ($userId === null && $link->directory_user_id !== null) {
            $link->directory_user_id = null; // the person it belonged to is gone from OpenLDAP
        }
        $link->save();
        $links->put(strtolower($account->guid), $link);

        return $link;
    }

    /**
     * @param  list<array<string,mixed>>  $plan
     * @param  list<AdAccount>  $accounts
     * @param  array<string,mixed>  $s
     * @param  array<string,mixed>  $report
     */
    private function brake(array $plan, array $accounts, array $s, bool $force, array &$report): void
    {
        $removing = count(array_filter($plan, fn ($p) => $p['op'] !== 'enable'));
        $enabled = count(array_filter($accounts, fn (AdAccount $a) => ! $a->disabled()));
        $limit = max((int) $s['max_changes_per_run'], (int) ceil($enabled * (int) $s['max_percent_per_run'] / 100));
        $report['limit'] = $limit;
        foreach ($plan as $p) {
            $this->count($report, $p['op'], $p['account']->sam, $p['reason']);
        }
        if (! $force && $removing > $limit) {
            $report['aborted'] = 'This run would disable or delete '.$removing.' AD accounts at once (the limit is '.$limit.'). Nothing was changed. Check the OpenLDAP sync; if it is expected, run again with "force".';
        }
    }

    /**
     * Role placement has its own limit with the same numbers: a rule change that would move or regroup many people at once (and
     * so change which Group Policy applies to them) stops, while disabling leavers still goes ahead.
     *
     * @param  array{ops:list<array<string,mixed>>,groups:array<string,mixed>,rules:int}  $placement
     * @param  list<AdAccount>  $accounts
     * @param  array<string,mixed>  $s
     * @param  array<string,mixed>  $report
     */
    private function placementBrake(array $placement, array $accounts, array $s, bool $force, array &$report): void
    {
        $report['role_rules'] = $placement['rules'];
        $changes = count(array_filter($placement['ops'], fn ($op) => $op['op'] !== 'group_create'));
        $enabled = count(array_filter($accounts, fn (AdAccount $a) => ! $a->disabled()));
        $limit = max((int) $s['max_changes_per_run'], (int) ceil($enabled * (int) $s['max_percent_per_run'] / 100));
        foreach ($placement['ops'] as $op) {
            $this->count($report, $op['op'], $op['sam'], match ($op['op']) {
                'place' => $op['path'] ?? '/',
                'group_add', 'group_remove' => $op['group'],
                default => null,
            });
        }
        if (! $force && $changes > $limit) {
            $report['placement_aborted'] = 'The role rules would move or change the groups of '.$changes.' accounts at once (the limit is '.$limit.'). No account was moved or regrouped. Check the rules with a preview; if it is expected, run again with "force".';
        }
    }

    /**
     * @param  list<array<string,mixed>>  $plan
     * @param  array<string,mixed>  $s
     * @param  array<string,mixed>  $report
     */
    private function apply(array $plan, ConnectorInstance $samba, string $marker, string $quarantine, array $s, array &$report, ?int $actor): void
    {
        $quarantineReady = false;
        foreach ($plan as $p) {
            /** @var AdAccount $account */
            $account = $p['account'];
            /** @var DirectoryAdAccount $link */
            $link = $p['link'];
            try {
                if ($p['op'] === 'disable') {
                    $this->directory->setEnabled($account, false, $marker, self::MARKER_OFF.now()->timestamp);
                    $dn = $account->dn;
                    $movedFrom = null;
                    if ($quarantine !== '' && ! AdAccount::within($account->dn, $quarantine)) {
                        if (! $quarantineReady) {
                            $this->directory->ensureOu($quarantine, 'Accounts DMS disabled because the person lost access in OpenLDAP');
                            $quarantineReady = true;
                        }
                        $movedFrom = $account->parentDn();
                        $dn = $this->directory->move($account->dn, $quarantine);
                    }
                    $link->forceFill(['state' => 'disabled', 'dn' => $dn, 'disabled_by_dms_at' => now(), 'disabled_reason' => $p['reason'], 'moved_from_dn' => $movedFrom ?? $link->moved_from_dn, 'last_changed_at' => now(), 'last_error' => null])->save();
                    $report['done']['disabled']++;
                    if ($p['user'] !== null && $s['logoff_sessions']) {
                        $report['done']['logoffs'] += $this->logoff($p['user'], $account->sam, $actor);
                    }
                } elseif ($p['op'] === 'enable') {
                    $dn = $account->dn;
                    $back = (string) $link->moved_from_dn;
                    if ($back !== '' && strcasecmp($account->parentDn(), $back) !== 0) {
                        $dn = $this->directory->move($account->dn, $back);
                        $account = new AdAccount($dn, $account->guid, $account->sid, $account->sam, $account->uac, $account->marker, $account->description);
                    }
                    $this->directory->setEnabled($account, true, $marker, self::MARKER_REENABLED);
                    $link->forceFill(['state' => 'enabled', 'dn' => $dn, 'disabled_by_dms_at' => null, 'disabled_reason' => null, 'moved_from_dn' => null, 'last_changed_at' => now(), 'last_error' => null])->save();
                    $report['done']['enabled']++;
                } else {
                    $this->directory->delete($account->dn);
                    $link->forceFill(['state' => 'deleted', 'last_changed_at' => now(), 'last_error' => null])->save();
                    $report['done']['deleted']++;
                }
                $this->audit->log('identity.ad_account.'.$p['op'], 'directory_ad_account', $link->id, null, [
                    'sam_account_name' => $account->sam, 'reason' => $p['reason'], 'dn' => $link->dn, 'person' => $p['user']?->id,
                ], $actor);
            } catch (Throwable $e) {
                $message = $this->connectors->scrub($samba, $e->getMessage());
                $link->forceFill(['last_error' => $message])->save();
                $report['done']['failed']++;
                $this->count($report, 'failed', $account->sam, $p['op'], $message);
            }
        }
    }

    /**
     * Logs the person off the computers where they signed in with DMS recently. Only agents that honour "user" get the command;
     * an older agent would sign everybody out, so it is skipped (the AD account is disabled anyway).
     */
    private function logoff(DirectoryUser $user, string $sam, ?int $actor): int
    {
        $deviceIds = IdentityLogonEvent::query()
            ->whereRaw('LOWER(username) = ?', [strtolower((string) $user->username)])
            ->whereIn('result', ['in_sync', 'aligned', 'changed'])
            ->where('at', '>=', now()->subHours(self::SESSION_WINDOW_HOURS))
            ->whereNotNull('device_id')->distinct()->pluck('device_id')->all();
        if ($deviceIds === []) {
            return 0;
        }
        $capable = Device::query()->whereIn('id', $deviceIds)->get(['id', 'agent_version'])
            ->filter(fn (Device $d) => version_compare((string) $d->agent_version, self::USER_LOGOFF_MIN_AGENT, '>='))
            ->pluck('id')->values()->all();
        if ($capable === []) {
            return 0;
        }
        try {
            $this->protection->submit(new CommandSubmission(ProtectionActionCatalog::POWER, [
                'action' => 'logoff', 'user' => $sam, 'delay_seconds' => 60,
                'message' => 'Your account is no longer active. You will be signed out in one minute; save your work.',
            ], deviceIds: $capable, reason: 'Account lifecycle: '.$sam.' lost access in OpenLDAP', origin: 'system', requestedBy: $actor, expiresInMinutes: 60 * self::SESSION_WINDOW_HOURS));
        } catch (Throwable $e) {
            report($e);

            return 0;
        }

        return count($capable);
    }

    /**
     * One line of the report; the page words it. $kind: disable, enable, delete, orphan, disabled_elsewhere or failed. $detail is
     * the reason (disabled, deleted, suspended, orphan, active) or, for a failure, the operation, with the directory's $error.
     *
     * @param  array<string,mixed>  $report
     */
    private function count(array &$report, string $kind, string $sam, ?string $detail = null, ?string $error = null): void
    {
        if ($kind !== 'failed') {
            $report['planned'][$kind] = ($report['planned'][$kind] ?? 0) + 1;
        }
        if (count($report['changes']) < self::MAX_CHANGE_LINES) {
            $report['changes'][] = array_filter(['kind' => $kind, 'sam' => $sam, 'detail' => $detail, 'error' => $error], fn ($v) => $v !== null);
        } else {
            $report['changes_truncated'] = true;
        }
    }

    /** @return array<string,mixed> */
    private function emptyReport(bool $dryRun, string $mode): array
    {
        return [
            'dry_run' => $dryRun, 'mode' => $mode, 'started_at' => now()->toIso8601String(), 'finished_at' => null, 'aborted' => null, 'limit' => null,
            'accounts' => ['total' => 0, 'in_line' => 0, 'orphans' => 0, 'no_ad_account' => 0, 'unmappable' => 0, 'placed_elsewhere' => 0],
            'planned' => [], 'done' => ['disabled' => 0, 'enabled' => 0, 'deleted' => 0, 'failed' => 0, 'logoffs' => 0, 'placed' => 0, 'group_added' => 0, 'group_removed' => 0, 'groups_created' => 0],
            'placement_aborted' => null, 'role_rules' => 0,
            'changes' => [], 'changes_truncated' => false,
        ];
    }

    /** @param array<string,mixed> $report */
    private function finish(array &$report, bool $preview, ?int $actor): void
    {
        $report['finished_at'] = now()->toIso8601String();
        ControlPlaneSetting::query()->updateOrCreate(['key' => $this->reportKey($preview)], ['value' => ['value' => $report]]);
        $this->audit->log($preview ? 'identity.lifecycle.preview' : 'identity.lifecycle.run', 'identity_lifecycle', 'identity.lifecycle', null, [
            'dry_run' => $report['dry_run'], 'aborted' => $report['aborted'], 'accounts' => $report['accounts'], 'planned' => $report['planned'], 'done' => $report['done'],
        ], $actor);
    }

    private function reportKey(bool $preview): string
    {
        return 'identity.lifecycle.'.($preview ? 'preview' : 'last');
    }
}
