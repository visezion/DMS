<?php

namespace App\Services\GroupPolicy\SambaTool;

/** Runs samba-tool, on this server or over SSH. Tests bind Tests\Support\FakeSambaToolRunner. */
interface SambaToolRunner
{
    /** Runs one call against the domain controller; throws SambaToolException on a non-zero exit or a timeout. */
    public function run(SambaToolTarget $target, SambaToolInvocation $invocation): SambaToolResult;

    /** The samba-tool version string where the target runs it, or null when it is not installed or cannot be reached. */
    public function version(SambaToolTarget $target): ?string;
}
