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
 * built-in Administrator login DMS creates its Windows sign-in account with only the rights it needs, optionally lets OpenLDAP
 * own the password rules, and stores what it needs in the Samba AD connection. Running it again repairs the rights and replaces
 * the passwords. Also trusts the SSH host key from the console.
 *
 *  Windows sign-in account   created by DMS; resets passwords and creates users inside the managed OU only.
 *  Group Policy              uses the built-in Administrator login (stored encrypted): Samba writes GPO files in SYSVOL as
 *                            the Linux user an account maps to, and only Administrator maps to root.
 */
class SambaSetupService
{
    public const SIGNIN_ACCOUNT = 'dms-signin';
    public const GPO_ACCOUNT = 'dms-gpo';
    private const USER_CLASS = 'bf967aba-0de6-11d0-a285-00aa003049e2';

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
     * @param  array{signin?:bool,gpo?:bool,password_policy?:bool}  $parts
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
        $needsTool = ! empty($parts['signin']) || ! empty($parts['gpo']) || ! empty($parts['password_policy']);
        if ($needsTool) {
            $this->requireTool();
        }
        $sam = preg_replace('/^.*[\\\\]|@.*$/', '', $adminUser);
        $tool = $this->availability->target($sam, $adminPassword);
        $serviceOu = 'OU=DMS Service Accounts,'.$base;
        $config = [];
        $secrets = [];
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

            if (! empty($parts['signin'])) {
                $managed = trim((string) $context->config('managed_ou')) ?: 'OU=DMS Managed Users,'.$base;
                $step('OU for people who sign in with DMS', fn () => $this->directory->ensureOu($managed, 'Users created and maintained by DMS Windows sign-in') ? 'Created '.$managed : 'Already there.');
                $password = self::password();
                $account = $step('Windows sign-in account', fn () => $this->directory->ensureAccount(self::SIGNIN_ACCOUNT, $serviceOu, 'DMS Windows sign-in: resets passwords and creates users in the managed OU only', $password));
                $step('Rights on the managed OU only', function () use ($tool, $managed, $base, $account) {
                    $this->runner->run($tool, SambaToolCommands::dsaclSet($managed, $base, '(OA;CI;CCDC;'.self::USER_CLASS.';;'.$account['sid'].')'));
                    $this->runner->run($tool, SambaToolCommands::dsaclSet($managed, $base, '(OA;CIIO;GA;;'.self::USER_CLASS.';'.$account['sid'].')'));

                    return 'Create users, reset passwords and change user attributes inside '.$managed.'.';
                });
                $config += ['bind_dn' => $account['dn'], 'managed_ou' => $managed];
                $secrets['bind_password'] = $password;
            }

            if (! empty($parts['gpo'])) {
                // Samba writes GPO files (SYSVOL) as the Linux user an account maps to. Only the built-in Administrator maps to
                // root; any other account, even a Domain Admin, leaves new GPO folders it cannot write (verified on 4.19).
                $step('Group Policy uses the built-in Administrator', function () use ($sam) {
                    $sid = $this->directory->accountSid($sam);
                    if ($sid === null || ! str_ends_with($sid, '-500')) {
                        throw new RuntimeException('Give the built-in Administrator account of the domain. Samba writes Group Policy files correctly only for that account.');
                    }

                    return 'This login is stored encrypted for Group Policy changes; every use is audited.';
                });
                $step('Remove the earlier '.self::GPO_ACCOUNT.' account', fn () => $this->directory->deleteDmsAccount(self::GPO_ACCOUNT, $serviceOu, 'DMS Group Policy') ? 'Removed (no longer needed).' : 'None to remove.');
                $config['gpo_admin_user'] = $sam;
                $secrets['gpo_admin_password'] = $adminPassword;
            }

            if (! empty($parts['password_policy'])) {
                $step('Password rules follow OpenLDAP', function () use ($tool) {
                    $this->runner->run($tool, SambaToolCommands::passwordSettingsDeferToOpenLdap());

                    return 'Complexity, history, minimum length and age turned off in the domain; OpenLDAP decides.';
                });
            }

            $step('Save in the Samba AD connection', function () use ($config, $secrets, $actor, $parts) {
                $this->save($config, $secrets, $actor);

                return ! empty($parts['gpo']) ? 'Stored encrypted, including the Administrator login for Group Policy.' : 'Stored encrypted. The administrator password was not stored.';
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
    private function save(array $config, array $secrets, ?int $actor): void
    {
        $instance = $this->instance()->fresh();
        $this->connectors->update($instance, $instance->name, array_merge((array) $instance->config, $config, $secrets), $actor);
        $this->availability->refresh();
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
