<?php

namespace App\Services\GroupPolicy\Setup;

use App\Models\ConnectorInstance;
use App\Services\AuditLogger;
use App\Services\GroupPolicy\GroupPolicyAvailability;
use App\Services\GroupPolicy\SambaTool\SambaToolCommands;
use App\Services\GroupPolicy\SambaTool\SambaToolRunner;
use App\Services\GroupPolicy\SambaTool\SambaToolTarget;
use App\Services\GroupPolicy\SambaTool\SshSambaToolRunner;
use App\Services\Integrations\ConnectorManager;
use RuntimeException;
use Throwable;

/**
 * Prepares a Samba AD domain for DMS from the DMS console, so nobody has to log in to a domain controller: with the domain's
 * built-in Administrator login DMS creates its accounts with only the rights they need, gives the people who sign in with DMS
 * their own fine-grained password policy (the domain rules stay), and stores what it needs in the Samba AD connection. Running it
 * again repairs the rights (and removes the full control older versions granted) and replaces the passwords. Also trusts the SSH
 * host key from the console.
 *
 *  Windows sign-in account   created by DMS; creates users, resets their passwords and writes userAccountControl and the marker,
 *                            inside the managed OU only.
 *  Lifecycle account         created by DMS; disables, enables and moves accounts inside the managed OU, and creates and fills
 *                            the role-rule groups in OU=DMS Groups only; no password rights.
 *  Group Policy              uses the built-in Administrator login (stored encrypted): Samba writes GPO files in SYSVOL as
 *                            the Linux user an account maps to, and only Administrator maps to root.
 */
class SambaSetupService
{
    public const SIGNIN_ACCOUNT = 'dms-signin';
    public const GPO_ACCOUNT = 'dms-gpo';
    public const SYNC_ACCOUNT = 'dms-sync';
    public const PSO_NAME = 'DMS OpenLDAP users';
    public const PSO_GROUP = 'dms-password-policy';
    public const PSO_GROUP_NAME = 'DMS OpenLDAP Password Policy';
    private const PSO_PRECEDENCE = 10;
    // Schema and extended-right GUIDs (the same in every AD forest).
    private const USER_CLASS = 'bf967aba-0de6-11d0-a285-00aa003049e2';
    private const OU_CLASS = 'bf967aa5-0de6-11d0-a285-00aa003049e2';
    private const GROUP_CLASS = 'bf967a9c-0de6-11d0-a285-00aa003049e2';
    private const RESET_PASSWORD = '00299570-246d-11d0-a768-00aa006e0529';
    private const UAC_ATTRIBUTE = 'bf967a68-0de6-11d0-a285-00aa003049e2';
    private const NAME_ATTRIBUTE = 'bf967a0e-0de6-11d0-a285-00aa003049e2';
    private const CN_ATTRIBUTE = 'bf96793f-0de6-11d0-a285-00aa003049e2';
    private const MEMBER_ATTRIBUTE = 'bf9679c0-0de6-11d0-a285-00aa003049e2';

    public function __construct(
        private readonly GroupPolicyAvailability $availability,
        private readonly SambaDirectoryAdmin $directory,
        private readonly SambaToolRunner $runner,
        private readonly ConnectorManager $connectors,
        private readonly AuditLogger $audit,
    ) {
    }

    /** The SSH host key the configured host presents, for the admin to compare and trust in the console. */
    public function presentedHostKey(): string
    {
        $target = $this->availability->target();

        return SshSambaToolRunner::presentedFingerprint($target->sshHost, $target->sshPort);
    }

    public function trustHostKey(string $fingerprint, ?int $actor): void
    {
        $presented = $this->presentedHostKey();
        if (! hash_equals($presented, trim($fingerprint))) {
            throw new RuntimeException('The host now presents a different key ('.$presented.'). Look again before trusting it.');
        }
        $this->save(['ssh_host_key_sha256' => $presented], [], $actor);
        $this->audit->log('gpo.setup.host_key_trusted', 'connector_instance', (string) $this->instance()->id, null, ['fingerprint' => $presented], $actor);
    }

    /**
     * @param  array{signin?:bool,lifecycle?:bool,gpo?:bool,gpo_per_session?:bool,password_policy?:bool,restore_password_rules?:bool}  $parts  gpo_per_session: keep only the Administrator user name; changes are unlocked per session
     * @return list<array{step:string,ok:bool,detail:string}>
     */
    public function run(string $adminUser, #[\SensitiveParameter] string $adminPassword, array $parts, ?int $actor): array
    {
        $instance = $this->instance();
        $context = $this->connectors->context($instance);
        $base = trim((string) $context->config('base_dn'));
        if ($base === '' || preg_match('/^[A-Za-z0-9._$@\\\\-]{1,104}$/', $adminUser) !== 1 || $adminPassword === '') {
            throw new RuntimeException('Give a domain administrator user name and password.');
        }
        $needsTool = array_filter($parts) !== [];
        if ($needsTool) {
            $this->requireTool();
        }
        $sam = preg_replace('/^.*[\\\\]|@.*$/', '', $adminUser);
        $tool = $this->availability->target($sam, $adminPassword);
        $serviceOu = 'OU=DMS Service Accounts,'.$base;
        $config = [];
        $secrets = [];
        $clear = [];
        $log = [];
        $step = function (string $name, callable $fn) use (&$log): mixed {
            try {
                $result = $fn();
                $log[] = ['step' => $name, 'ok' => true, 'detail' => is_string($result) ? $result : ''];

                return $result;
            } catch (Throwable $e) {
                $log[] = ['step' => $name, 'ok' => false, 'detail' => $this->connectors->scrub($this->instance(), $e->getMessage())];
                throw new SetupStepFailed($name);
            }
        };

        try {
            $step('Sign in to the domain as '.$adminUser, function () use ($adminUser, $adminPassword) {
                $this->directory->open($adminUser, $adminPassword);

                return 'Connected over an encrypted connection.';
            });
            $step('OU for DMS service accounts', fn () => $this->directory->ensureOu($serviceOu, 'Accounts DMS uses to work in this domain') ? 'Created '.$serviceOu : 'Already there.');

            $managed = trim((string) $context->config('managed_ou')) ?: 'OU=DMS Managed Users,'.$base;
            $markerGuid = null;
            $marker = function () use (&$markerGuid, $context): string {
                $attribute = trim((string) $context->config('marker_attribute')) ?: 'adminDescription';

                return $markerGuid ??= $this->directory->schemaGuid($attribute)
                    ?? throw new RuntimeException('The marker attribute "'.$attribute.'" is not in the domain schema.');
            };

            if (! empty($parts['signin'])) {
                $step('OU for people who sign in with DMS', fn () => $this->directory->ensureOu($managed, 'Users created and maintained by DMS Windows sign-in') ? 'Created '.$managed : 'Already there.');
                $password = self::password();
                $account = $step('Windows sign-in account', fn () => $this->directory->ensureAccount(self::SIGNIN_ACCOUNT, $serviceOu, 'DMS Windows sign-in: resets passwords and creates users in the managed OU only', $password));
                $step('Rights on the managed OU only', function () use ($tool, $managed, $base, $account, $marker) {
                    foreach (self::signinAces($account['sid'], $marker()) as $ace) {
                        $this->runner->run($tool, SambaToolCommands::dsaclSet($managed, $base, $ace));
                    }

                    return 'Create users, reset their passwords, and write userAccountControl and the marker attribute in the managed OU. Nothing else.';
                });
                $step('Remove the full control older DMS versions granted', function () use ($tool, $managed, $base, $account) {
                    $removed = [];
                    foreach (self::legacySigninAces($account['sid']) as $ace) {
                        try {
                            $this->runner->run($tool, SambaToolCommands::dsaclDelete($managed, $base, $ace));
                            $removed[] = $ace;
                        } catch (Throwable $e) {
                            // Not there (a new domain), or samba-tool older than 4.17 without "dsacl delete": reported, not fatal.
                            if (stripos($e->getMessage(), 'no such') === false && stripos($e->getMessage(), 'not found') === false && stripos($e->getMessage(), 'not exist') === false) {
                                return 'Could not remove it automatically ('.$this->connectors->scrub($this->instance(), $e->getMessage()).'). Remove the "Full control" entry of '.self::SIGNIN_ACCOUNT.' on '.$managed.' by hand, or update Samba to 4.17 or later and run this again.';
                            }
                        }
                    }

                    return $removed === [] ? 'None found.' : 'Removed.';
                });
                $config += ['bind_dn' => $account['dn'], 'managed_ou' => $managed];
                $secrets['bind_password'] = $password;
            }

            if (! empty($parts['lifecycle'])) {
                $step('OU for people who sign in with DMS', fn () => $this->directory->ensureOu($managed, 'Users created and maintained by DMS Windows sign-in') ? 'Created '.$managed : 'Already there.');
                $password = self::password();
                $sync = $step('Account lifecycle account', fn () => $this->directory->ensureAccount(self::SYNC_ACCOUNT, $serviceOu, 'DMS account lifecycle: disables, enables and moves people in the managed OU only', $password));
                $step('Lifecycle rights on the managed OU only', function () use ($tool, $managed, $base, $sync, $marker) {
                    foreach (self::lifecycleAces($sync['sid'], $marker()) as $ace) {
                        $this->runner->run($tool, SambaToolCommands::dsaclSet($managed, $base, $ace));
                    }

                    return 'Disable, enable, move and (only if you allow deletion) delete people\'s accounts in the managed OU. No password rights.';
                });
                $groupsOu = trim((string) $context->config('groups_ou')) ?: 'OU=DMS Groups,'.$managed;
                $step('OU for DMS security groups', fn () => $this->directory->ensureOu($groupsOu, 'Security groups DMS role rules create and fill') ? 'Created '.$groupsOu : 'Already there.');
                $step('Group rights on that OU only', function () use ($tool, $groupsOu, $base, $sync) {
                    foreach (self::groupAces($sync['sid']) as $ace) {
                        $this->runner->run($tool, SambaToolCommands::dsaclSet($groupsOu, $base, $ace));
                    }

                    return 'Create security groups and change their members in this OU. Groups anywhere else, including the built-in ones, stay out of reach.';
                });
                $config += ['sync_bind_dn' => $sync['dn'], 'managed_ou' => $managed, 'groups_ou' => $groupsOu];
                $secrets['sync_bind_password'] = $password;
            }

            if (! empty($parts['gpo'])) {
                // Samba writes GPO files (SYSVOL) as the Linux user an account maps to. Only the built-in Administrator maps to
                // root; any other account, even a Domain Admin, leaves new GPO folders it cannot write (verified on 4.19).
                $step('Group Policy uses the built-in Administrator', function () use ($sam) {
                    $sid = $this->directory->accountSid($sam);
                    if ($sid === null || ! str_ends_with($sid, '-500')) {
                        throw new RuntimeException('Give the built-in Administrator account of the domain. Samba writes Group Policy files correctly only for that account.');
                    }

                    return ! empty($parts['gpo_per_session'])
                        ? 'Only the user name is kept. Group Policy changes are unlocked with this password per session; it is never stored.'
                        : 'This login is stored encrypted for Group Policy changes; every use is audited.';
                });
                $step('Remove the earlier '.self::GPO_ACCOUNT.' account', fn () => $this->directory->deleteDmsAccount(self::GPO_ACCOUNT, $serviceOu, 'DMS Group Policy') ? 'Removed (no longer needed).' : 'None to remove.');
                $config['gpo_admin_user'] = $sam;
                if (! empty($parts['gpo_per_session'])) {
                    $clear[] = 'gpo_admin_password';
                } else {
                    $secrets['gpo_admin_password'] = $adminPassword;
                }
            }

            if (! empty($parts['password_policy'])) {
                $group = 'CN='.self::PSO_GROUP_NAME.','.$serviceOu;
                $step('Group for people who sign in with DMS', fn () => $this->directory->ensureGroup($group, self::PSO_GROUP, 'People DMS Windows sign-in manages; the DMS password policy applies to them') ? 'Created '.$group : 'Already there.');
                $step('Password policy for those people only', function () use ($tool) {
                    try {
                        $this->runner->run($tool, SambaToolCommands::psoCreate(self::PSO_NAME, self::PSO_PRECEDENCE));
                    } catch (Throwable $e) {
                        if (stripos($e->getMessage(), 'already exists') === false) {
                            throw $e;
                        }
                        $this->runner->run($tool, SambaToolCommands::psoSet(self::PSO_NAME));
                    }
                    try {
                        $this->runner->run($tool, SambaToolCommands::psoApply(self::PSO_NAME, self::PSO_GROUP));
                    } catch (Throwable $e) {
                        if (stripos($e->getMessage(), 'already') === false) {
                            throw $e;
                        }
                    }

                    return 'Their AD password is a copy of the OpenLDAP one, so complexity, history and age are off for them only. Lockout after 10 attempts stays on. The domain\'s own password rules are unchanged.';
                });
                $step('Sign-in account may add people to the group', function () use ($tool, $group, $base) {
                    $sid = $this->directory->accountSid(self::SIGNIN_ACCOUNT) ?? throw new RuntimeException('Set up the Windows sign-in account first (tick it as well).');
                    $this->runner->run($tool, SambaToolCommands::dsaclSet($group, $base, '(OA;;WP;'.self::MEMBER_ATTRIBUTE.';;'.$sid.')'));

                    return 'New accounts join the group before their first password is set.';
                });
                $step('People who already signed in', function () use ($managed) {
                    $users = $this->directory->usersIn($managed);
                    foreach ($users as $dn) {
                        $this->directory->addToGroup(self::PSO_GROUP, $dn);
                    }

                    return count($users).' account(s) in the group.';
                });
                $config['password_policy_group_dn'] = $group;
            }

            if (! empty($parts['restore_password_rules'])) {
                $step('Domain password rules back to the defaults', function () use ($tool) {
                    $this->runner->run($tool, SambaToolCommands::passwordSettingsDefaults());

                    return 'Complexity on, history 24, minimum length 7, minimum age 1 day for the domain. The maximum age was not changed.';
                });
            }

            $step('Save in the Samba AD connection', function () use ($config, $secrets, $clear, $actor, $parts) {
                $this->save($config, $secrets, $actor, $clear);

                return ! empty($parts['gpo']) && empty($parts['gpo_per_session']) ? 'Stored encrypted, including the Administrator login for Group Policy.' : 'Stored encrypted. The administrator password was not stored.';
            });
        } catch (SetupStepFailed) {
            // The log says which step failed and why; earlier steps stay done (running again repeats them safely).
        } finally {
            $this->directory->close();
            $this->availability->forgetChecks();
        }

        $this->audit->log('gpo.setup.run', 'connector_instance', (string) $instance->id, null, [
            'admin' => $adminUser, 'parts' => array_keys(array_filter($parts)), 'steps' => array_map(fn ($s) => ['step' => $s['step'], 'ok' => $s['ok']], $log),
        ], $actor);

        return $log;
    }

    /**
     * Switches an install that stores the Administrator password to unlock per session: the stored password is removed, the
     * user name stays. Changes then need the password each session.
     */
    public function forgetStoredAdminPassword(?int $actor): void
    {
        $this->save([], [], $actor, ['gpo_admin_password']);
        $this->audit->log('gpo.admin_password.forgotten', 'connector_instance', (string) $this->instance()->id, null, ['mode' => 'per_session'], $actor);
    }

    private function requireTool(): void
    {
        $context = $this->connectors->context($this->instance());
        $ssh = trim((string) $context->config('gpo_channel')) === SambaToolTarget::SSH;
        if (! $ssh && (string) config('gpo.os_family', PHP_OS_FAMILY) === 'Windows') {
            throw new RuntimeException('Setting up rights runs samba-tool. On a Windows DMS server, set "Where samba-tool runs" to ssh first.');
        }
        if ($ssh && trim((string) $context->config('ssh_host_key_sha256')) === '') {
            throw new RuntimeException('Trust the SSH host key first (below).');
        }
    }

    private function instance(): ConnectorInstance
    {
        return $this->availability->instance() ?? throw new RuntimeException('Enable the Samba AD connection first.');
    }

    /** Merges changes into the connection (its current settings and saved secrets stay). */
    private function save(array $config, array $secrets, ?int $actor, array $clearSecrets = []): void
    {
        $instance = $this->instance()->fresh();
        $this->connectors->update($instance, $instance->name, array_merge((array) $instance->config, $config, $secrets), $actor, $clearSecrets);
        $this->availability->refresh();
    }

    /**
     * The sign-in account: create users, reset their passwords, write userAccountControl (a new account starts disabled and is enabled
     * once its password is set) and the marker. No delete, no other attribute, no full control.
     *
     * @return list<string>
     */
    public static function signinAces(string $sid, string $markerGuid): array
    {
        return [
            '(OA;CI;CC;'.self::USER_CLASS.';;'.$sid.')',
            '(OA;CIIO;CR;'.self::RESET_PASSWORD.';'.self::USER_CLASS.';'.$sid.')',
            '(OA;CIIO;WP;'.self::UAC_ATTRIBUTE.';'.self::USER_CLASS.';'.$sid.')',
            '(OA;CIIO;WP;'.strtolower($markerGuid).';'.self::USER_CLASS.';'.$sid.')',
        ];
    }

    /**
     * What setups before the least-privilege change granted the sign-in account (removed when found).
     *
     * @return list<string>
     */
    public static function legacySigninAces(string $sid): array
    {
        return ['(OA;CIIO;GA;;'.self::USER_CLASS.';'.$sid.')', '(OA;CI;CCDC;'.self::USER_CLASS.';;'.$sid.')'];
    }

    /**
     * The lifecycle account: disable and enable (userAccountControl, marker), move into and out of the quarantine OU (create and
     * delete user objects, write name and cn), and create that OU. No password rights.
     *
     * @return list<string>
     */
    public static function lifecycleAces(string $sid, string $markerGuid): array
    {
        return [
            '(OA;CIIO;WP;'.self::UAC_ATTRIBUTE.';'.self::USER_CLASS.';'.$sid.')',
            '(OA;CIIO;WP;'.strtolower($markerGuid).';'.self::USER_CLASS.';'.$sid.')',
            '(OA;CI;CCDC;'.self::USER_CLASS.';;'.$sid.')',
            '(OA;CIIO;WP;'.self::NAME_ATTRIBUTE.';'.self::USER_CLASS.';'.$sid.')',
            '(OA;CIIO;WP;'.self::CN_ATTRIBUTE.';'.self::USER_CLASS.';'.$sid.')',
            '(OA;CI;CC;'.self::OU_CLASS.';;'.$sid.')',
        ];
    }

    /**
     * The lifecycle account on OU=DMS Groups: create group objects and write the member attribute of groups in that OU. Nothing
     * outside it, so role rules can never change a built-in or hand-made group elsewhere.
     *
     * @return list<string>
     */
    public static function groupAces(string $sid): array
    {
        return [
            '(OA;CI;CC;'.self::GROUP_CLASS.';;'.$sid.')',
            '(OA;CIIO;WP;'.self::MEMBER_ATTRIBUTE.';'.self::GROUP_CLASS.';'.$sid.')',
        ];
    }

    /** 32 random characters with upper case, lower case, digits and symbols (meets any complexity rule). */
    public static function password(): string
    {
        $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '-_.!@%+='];
        $all = implode('', $sets);
        $chars = array_map(fn ($set) => $set[random_int(0, strlen($set) - 1)], $sets);
        while (count($chars) < 32) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }
}
