<?php

namespace App\Services\Printing\Server;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/** Runs smbclient with Symfony Process: argument array (no shell), a hard timeout, no stdin. */
final class ProcessSmbClientRunner implements SmbClientRunner
{
    public function run(array $command, int $timeoutSeconds): array
    {
        if ((new ExecutableFinder())->find($command[0]) === null) {
            return ['exit' => 127, 'stdout' => '', 'stderr' => $command[0].': not found'];
        }
        try {
            $process = new Process($command, null, null, null, $timeoutSeconds);
            $process->run();

            return ['exit' => (int) $process->getExitCode(), 'stdout' => $process->getOutput(), 'stderr' => $process->getErrorOutput()];
        } catch (ProcessTimedOutException) {
            return ['exit' => 124, 'stdout' => '', 'stderr' => 'timed out'];
        } catch (Throwable $e) {
            return ['exit' => 127, 'stdout' => '', 'stderr' => 'could not start '.$command[0]];
        }
    }
}
