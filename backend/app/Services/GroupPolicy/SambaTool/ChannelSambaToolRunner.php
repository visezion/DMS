<?php

namespace App\Services\GroupPolicy\SambaTool;

/** Runs samba-tool where the Samba AD connection says: on this server, or on a Linux host by SSH. */
final class ChannelSambaToolRunner implements SambaToolRunner
{
    public function __construct(private readonly ProcessSambaToolRunner $local, private readonly SshSambaToolRunner $ssh)
    {
    }

    public function run(SambaToolTarget $target, SambaToolInvocation $invocation): SambaToolResult
    {
        return $this->runner($target)->run($target, $invocation);
    }

    public function version(SambaToolTarget $target): ?string
    {
        return $this->runner($target)->version($target);
    }

    private function runner(SambaToolTarget $target): SambaToolRunner
    {
        return $target->channel === SambaToolTarget::SSH ? $this->ssh : $this->local;
    }
}
