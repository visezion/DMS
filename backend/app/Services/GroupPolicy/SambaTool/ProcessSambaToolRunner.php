<?php

namespace App\Services\GroupPolicy\SambaTool;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs samba-tool on this server against the domain controller. Each call gets its own private folder (0700) holding the
 * authentication file (0600, the only place the GPO admin password is written), a generated minimal smb.conf (so samba-tool
 * needs no system configuration and keeps its caches inside the folder) and the JSON content of load/remove. The folder is
 * wiped in every case. samba-tool gets an argument list (no shell) and none of this server's environment, so database
 * passwords or the application key never reach it.
 */
final class ProcessSambaToolRunner implements SambaToolRunner
{
    public function run(SambaToolTarget $target, SambaToolInvocation $invocation): SambaToolResult
    {
        SambaToolScript::check($target);
        $dir = storage_path('app'.DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'gpo-run'.DIRECTORY_SEPARATOR.bin2hex(random_bytes(12)));
        $auth = $dir.DIRECTORY_SEPARATOR.'auth';
        try {
            if (! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                throw new SambaToolException('DMS could not create its private working folder for samba-tool.');
            }
            @chmod($dir, 0700);
            @mkdir($dir.DIRECTORY_SEPARATOR.'state', 0700);
            foreach (SambaToolScript::files($target, $invocation, $dir, DIRECTORY_SEPARATOR) as $name => $content) {
                $this->writePrivate($dir.DIRECTORY_SEPARATOR.$name, $content);
            }
            $location = null;
            if ($invocation->tmpDir !== null) {
                @mkdir($invocation->tmpDir, 0700, true);
                $location = $invocation->tmpDir;
            }

            $process = new Process(SambaToolScript::argv($target, $invocation, $dir, DIRECTORY_SEPARATOR, $invocation->tmpDir), $dir, $this->environment($dir));
            $process->setTimeout($target->timeout);
            $started = hrtime(true);
            try {
                $process->run();
            } catch (ProcessTimedOutException) {
                throw new SambaToolException("samba-tool did not finish within {$target->timeout} seconds.");
            }
            $result = new SambaToolResult(
                (int) $process->getExitCode(),
                SambaToolScript::scrub($process->getOutput(), $target, $dir),
                SambaToolScript::scrub($process->getErrorOutput(), $target, $dir),
                (int) round((hrtime(true) - $started) / 1e6),
                $location,
            );
            if ($result->exitCode !== 0) {
                throw SambaToolScript::failure($invocation, $result);
            }

            return $result;
        } finally {
            if (is_file($auth)) {
                @file_put_contents($auth, str_repeat("\0", max(64, (int) @filesize($auth))));
            }
            File::deleteDirectory($dir);
        }
    }

    public function version(SambaToolTarget $target): ?string
    {
        try {
            $process = new Process([$target->toolPath, '--version'], null, $this->environment(sys_get_temp_dir()));
            $process->setTimeout(15);
            $process->run();

            return $process->getExitCode() === 0 ? SambaToolScript::version($process->getOutput()) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** Creates the file exclusively and narrows it to the owner before any content is written. */
    private function writePrivate(string $path, string $content): void
    {
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            throw new SambaToolException('DMS could not create a private file for samba-tool.');
        }
        @chmod($path, 0600);
        fwrite($handle, $content);
        fclose($handle);
    }

    /** A clean environment: every inherited variable is removed, only these are set. */
    private function environment(string $home): array
    {
        $inherited = [];
        foreach (array_merge($_SERVER, $_ENV, (array) getenv()) as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $inherited[$key] = false;
            }
        }

        return array_merge($inherited, ['HOME' => $home, 'TMPDIR' => $home, 'LANG' => 'C.UTF-8', 'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin']);
    }
}
