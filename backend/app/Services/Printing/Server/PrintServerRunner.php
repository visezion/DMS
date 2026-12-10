<?php

namespace App\Services\Printing\Server;

use App\Support\Ssh\PinnedSshTarget;

interface PrintServerRunner
{
    /** @throws PrintServerException when the host cannot be reached or trusted, or the command is not allowlisted or times out */
    public function run(PinnedSshTarget $target, PrintServerInvocation $invocation): PrintServerResult;
}
