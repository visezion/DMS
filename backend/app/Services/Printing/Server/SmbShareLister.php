<?php

namespace App\Services\Printing\Server;

use App\Integrations\Support\SafeUrl;
use App\Models\ConnectorInstance;
use App\Services\Integrations\ConnectorManager;
use App\Services\Printing\PrintingRules;
use InvalidArgumentException;

/**
 * Read-only: lists the shared PRINTERS of a Windows or Samba print server, from the DMS server, with `smbclient -L host -g`
 * (the -g output names the type of every share: Printer|name|comment, Disk|..., IPC|...). Nothing is changed on the server.
 *
 * The optional account of the connector (smb_user, secret smb_password) goes to smbclient in an authentication file (0600, in the
 * temp dir, deleted in finally), never on the command line. The password is scrubbed from everything that is returned or thrown.
 */
final class SmbShareLister
{
    public const MAX_SHARES = 500;
    public const TIMEOUT = 15; // well under the PHP request limit, so the finally that deletes the auth file always runs

    private readonly SmbClientRunner $runner;

    /** The runner is optional so the container can build this class; tests pass a fake. */
    public function __construct(private readonly ConnectorManager $connectors, ?SmbClientRunner $runner = null)
    {
        $this->runner = $runner ?? new ProcessSmbClientRunner();
    }

    /**
     * @return array{shares:list<array{name:string,comment:string}>,dropped:int,unusable:list<string>}
     *
     * @throws PrintServerException with a plain message
     */
    public function list(ConnectorInstance $instance): array
    {
        if ($instance->connector !== 'smb_print_server') {
            throw new PrintServerException('This connector is not a Samba or Windows print server.');
        }
        $context = $this->connectors->context($instance);
        $host = trim((string) $context->config('host', ''));
        if (preg_match('/'.str_replace('/', '\/', PrintingRules::HOST_STRICT).'/D', $host) !== 1) {
            throw new PrintServerException('The print server address is not a valid host name.');
        }
        try {
            $ip = SafeUrl::vet('https://'.$host.':445', (bool) $context->config('allow_private_network', true))['ip'];
        } catch (InvalidArgumentException $e) {
            throw new PrintServerException($e->getMessage());
        }
        $user = trim((string) $context->config('smb_user', ''));
        $password = (string) $context->secret('smb_password', '');
        $hasAccount = $user !== '';
        if (preg_match('/[\r\n\0]/', $user.$password) === 1) {
            throw new PrintServerException('The user name or password of the print server has a character that is not allowed.');
        }

        $authFile = null;
        try {
            if ($hasAccount) {
                $authFile = $this->authFile($user, $password);
            }
            // -L takes the vetted IP so the name is not resolved a second time; -g is the machine readable listing.
            $command = ['smbclient', '-g', '-L', $ip, $authFile !== null ? '-A' : '-N'];
            if ($authFile !== null) {
                $command[] = $authFile;
            }
            $result = $this->runner->run($command, self::TIMEOUT);
        } finally {
            if ($authFile !== null) {
                @unlink($authFile);
            }
        }

        $out = (string) $result['stdout'];
        $shares = self::parse($out);
        if ($result['exit'] !== 0 && $shares['shares'] === []) {
            throw new PrintServerException($this->failure((int) $result['exit'], $this->scrub((string) $result['stderr'].' '.$out, $password), $hasAccount));
        }

        return $shares;
    }

    /**
     * Printer shares of `smbclient -g` output. Hidden shares (name ending in $) and names a printer cannot use are dropped and counted.
     *
     * @return array{shares:list<array{name:string,comment:string}>,dropped:int,unusable:list<string>}
     */
    public static function parse(string $output): array
    {
        $shares = [];
        $dropped = 0;
        $unusable = [];
        foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
            $parts = explode('|', $line, 3);
            if (count($parts) < 2 || strcasecmp(trim($parts[0]), 'Printer') !== 0) {
                continue;
            }
            $name = trim($parts[1]);
            $hidden = str_ends_with($name, '$');
            if (! $hidden && ! PrintingRules::smbShare($name) && $name !== '' && count($unusable) < 50) {
                // A visible printer share whose name DMS cannot send to a PC (spaces, for example): named on the page with what to do.
                $unusable[] = mb_substr((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name), 0, 80);
            }
            if (count($shares) >= self::MAX_SHARES || $hidden || ! PrintingRules::smbShare($name) || isset($shares[strtolower($name)])) {
                $dropped++;

                continue;
            }
            $comment = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $parts[2] ?? ''));
            $shares[strtolower($name)] = ['name' => $name, 'comment' => mb_substr($comment, 0, 120)];
        }

        return ['shares' => array_values($shares), 'dropped' => $dropped, 'unusable' => $unusable];
    }

    private function authFile(string $user, string $password): string
    {
        $path = tempnam(sys_get_temp_dir(), 'dmsshare');
        if ($path === false) {
            throw new PrintServerException('DMS could not prepare the sign-in for the print server.');
        }
        @chmod($path, 0600);
        $domain = '';
        if (str_contains($user, '\\')) {
            [$domain, $user] = explode('\\', $user, 2);
        }
        $body = 'username='.$user."\npassword=".$password."\n".($domain !== '' ? 'domain='.$domain."\n" : '');
        if (file_put_contents($path, $body) === false) {
            @unlink($path);
            throw new PrintServerException('DMS could not prepare the sign-in for the print server.');
        }

        return $path;
    }

    private function scrub(string $text, string $password): string
    {
        if ($password !== '') {
            $text = str_replace($password, '***', $text);
        }

        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));
    }

    private function failure(int $exit, string $detail, bool $hasAccount): string
    {
        if ($exit === 127) {
            return 'The tool that lists shared printers (smbclient) is not installed on the DMS server.';
        }
        if ($exit === 124) {
            return 'The print server did not answer in time. Check that it is on and that port 445 is open from the DMS server.';
        }
        if (preg_match('/LOGON_FAILURE|ACCESS_DENIED|WRONG_PASSWORD|ACCOUNT_|PASSWORD_|NO_LOGON_SERVERS|SESSION_SETUP_FAILED|session setup failed/i', $detail) === 1) {
            return $hasAccount
                ? 'The print server refused the user name or password. Check them in the server settings.'
                : 'The print server does not list its printers without signing in. Add a username and password in the server settings.';
        }
        if (preg_match('/UNREACHABLE|CONNECTION_|IO_TIMEOUT|BAD_NETWORK_NAME|Connection to .* failed|unable to connect|HOST_UNREACHABLE/i', $detail) === 1) {
            return 'DMS could not reach the print server. Check the address and that port 445 is open from the DMS server.';
        }

        return 'The print server could not be read'.($detail !== '' ? ': '.mb_substr($detail, 0, 200) : '.');
    }
}
