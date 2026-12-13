<?php

namespace App\Services\Printing\Server;

/** Runs one smbclient command line (array arguments, no shell). Swapped for a fake in tests. */
interface SmbClientRunner
{
    /**
     * @param  list<string>  $command
     * @return array{exit:int,stdout:string,stderr:string} exit 124 = timed out, 127 = the tool is not installed
     */
    public function run(array $command, int $timeoutSeconds): array;
}
