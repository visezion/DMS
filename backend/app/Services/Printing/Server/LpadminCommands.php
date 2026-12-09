<?php

namespace App\Services\Printing\Server;

/**
 * The only builder of CUPS commands DMS runs on a print server. Allowlist: `lpstat -v`, `lpstat -p`,
 * `lpadmin -p <queue> -E -v <device-uri> -m everywhere`, `lpadmin -p <queue> -D <description> -L <location>`,
 * `lpadmin -x <queue>`. Every value is validated; argv arrays only.
 */
final class LpadminCommands
{
    public static function listDevices(): PrintServerInvocation
    {
        return new PrintServerInvocation('list_devices', ['lpstat', '-v']);
    }

    public static function listPrinters(): PrintServerInvocation
    {
        return new PrintServerInvocation('list_printers', ['lpstat', '-p']);
    }

    public static function createQueue(string $queue, string $deviceUri): PrintServerInvocation
    {
        self::queue($queue);
        if (! PrintServerValidation::deviceUri($deviceUri)) {
            throw new PrintServerException('The device URI must be ipp://, ipps:// or socket://host:port, without credentials, query or fragment.');
        }

        return new PrintServerInvocation('create_queue', ['lpadmin', '-p', $queue, '-E', '-v', $deviceUri, '-m', 'everywhere']);
    }

    public static function describeQueue(string $queue, string $description, string $location): PrintServerInvocation
    {
        self::queue($queue);
        if ($description === '' && $location === '') {
            throw new PrintServerException('Give a description, a location, or both.');
        }
        $argv = ['lpadmin', '-p', $queue];
        if ($description !== '') {
            if (! PrintServerValidation::text($description)) {
                throw new PrintServerException('The description may only contain letters, digits, spaces and . , _ : ( ) + # / - (up to 120 characters).');
            }
            array_push($argv, '-D', $description);
        }
        if ($location !== '') {
            if (! PrintServerValidation::text($location)) {
                throw new PrintServerException('The location may only contain letters, digits, spaces and . , _ : ( ) + # / - (up to 120 characters).');
            }
            array_push($argv, '-L', $location);
        }

        return new PrintServerInvocation('describe_queue', $argv);
    }

    public static function removeQueue(string $queue): PrintServerInvocation
    {
        self::queue($queue);

        return new PrintServerInvocation('remove_queue', ['lpadmin', '-x', $queue]);
    }

    /** True only for an argv that exactly matches one of the allowlisted shapes with valid values. */
    public static function isAllowed(array $argv): bool
    {
        $argv = array_values($argv);
        foreach ($argv as $a) {
            if (! is_string($a)) {
                return false;
            }
        }
        $n = count($argv);
        if ($argv === ['lpstat', '-v'] || $argv === ['lpstat', '-p']) {
            return true;
        }
        if ($n === 3 && $argv[0] === 'lpadmin' && $argv[1] === '-x') {
            return PrintServerValidation::queue($argv[2]);
        }
        if ($n === 8 && $argv[0] === 'lpadmin' && $argv[1] === '-p' && $argv[3] === '-E' && $argv[4] === '-v' && $argv[6] === '-m' && $argv[7] === 'everywhere') {
            return PrintServerValidation::queue($argv[2]) && PrintServerValidation::deviceUri($argv[5]);
        }
        if ($n === 5 && $argv[0] === 'lpadmin' && $argv[1] === '-p' && ($argv[3] === '-D' || $argv[3] === '-L')) {
            return PrintServerValidation::queue($argv[2]) && PrintServerValidation::text($argv[4]);
        }
        if ($n === 7 && $argv[0] === 'lpadmin' && $argv[1] === '-p' && $argv[3] === '-D' && $argv[5] === '-L') {
            return PrintServerValidation::queue($argv[2]) && PrintServerValidation::text($argv[4]) && PrintServerValidation::text($argv[6]);
        }
        return false;
    }

    private static function queue(string $queue): void
    {
        if (! PrintServerValidation::queue($queue)) {
            throw new PrintServerException('The queue name must start with a letter or digit and may contain only letters, digits, dot, underscore and hyphen (up to 80 characters).');
        }
    }
}
