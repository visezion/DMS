<?php

namespace App\Services;

use Symfony\Component\Process\Process;

class AgentBuildService
{
    /**
     * Always self-contained: Dms.Agent.Updater is a self-contained executable, so a framework-dependent agent fails to build
     * (NETSDK1151), and lab PCs have no .NET runtime to run one anyway.
     */
    public function build(string $version, string $runtime = 'win-x64'): array
    {
        $safeVersion = $this->sanitizeToken($version, 'build');
        $safeRuntime = $this->sanitizeToken($runtime, 'win-x64');

        $agentRoot = $this->resolveAgentRepositoryRoot();
        $outputRoot = storage_path('app'.DIRECTORY_SEPARATOR.'agent-releases'.DIRECTORY_SEPARATOR.'builds');

        if ($agentRoot === null || ! is_dir($agentRoot)) {
            $candidates = $this->agentRepositoryCandidates();
            throw new \RuntimeException('Agent repository folder not found. Checked paths: '.implode(', ', $candidates));
        }

        if (! is_dir($outputRoot)) {
            mkdir($outputRoot, 0775, true);
        }

        $powerShellScript = base_path('scripts'.DIRECTORY_SEPARATOR.'build-agent.ps1');
        $shellScript = base_path('scripts'.DIRECTORY_SEPARATOR.'build-agent.sh');
        $powerShell = $this->resolvePowerShellBinary();

        if ($powerShell !== null) {
            if (! is_file($powerShellScript)) {
                throw new \RuntimeException('Build script missing: '.$powerShellScript);
            }
            $process = new Process([
                $powerShell,
                '-NoProfile',
                '-ExecutionPolicy',
                'Bypass',
                '-File',
                $powerShellScript,
                '-AgentRoot', $agentRoot,
                '-OutputRoot', $outputRoot,
                '-Version', $safeVersion,
                '-Runtime', $safeRuntime,
                '-SelfContained', 'true',
            ], null, $this->windowsEnvironment());
        } else {
            if (! is_file($shellScript)) {
                throw new \RuntimeException('Build script missing: '.$shellScript);
            }
            $process = new Process([
                'sh',
                $shellScript,
                '--agent-root', $agentRoot,
                '--output-root', $outputRoot,
                '--version', $safeVersion,
                '--runtime', $safeRuntime,
                '--self-contained', 'true',
            ]);
        }

        // Record exactly which agent source goes into the build (a stale worktree once shipped a release without new code).
        $source = $this->describeSource($agentRoot);

        $process->setTimeout(1800);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new \RuntimeException("Agent build failed:\n".$process->getErrorOutput()."\n".$process->getOutput());
        }

        $output = trim($process->getOutput());
        $output = $source['summary']."\n".($source['warning'] !== null ? 'WARNING: '.$source['warning']."\n" : '').$output;
        preg_match('/Artifact:\s*(.+\.zip)/i', $output, $matches);
        $zipPath = $matches[1] ?? null;

        if (! $zipPath) {
            $candidates = glob($outputRoot.DIRECTORY_SEPARATOR.'dms-agent-'.$safeVersion.'-'.$safeRuntime.'-*.zip') ?: [];
            rsort($candidates);
            $zipPath = $candidates[0] ?? null;
        }

        if (! $zipPath || ! is_file($zipPath)) {
            throw new \RuntimeException('Build completed but ZIP artifact missing in '.$outputRoot);
        }

        // Sign DMS's own programs BEFORE the package hash is taken: the hash (and the package signature made from it) is the hash of what the PCs download.
        $signing = $this->signBuild($zipPath);
        $output .= "\n".$signing['log'];

        return [
            'zip_name' => basename($zipPath),
            'zip_full_path' => $zipPath,
            'size_bytes' => filesize($zipPath),
            'sha256' => hash_file('sha256', $zipPath),
            'log' => $output,
            'signed_thumbprint' => $signing['thumbprint'],
            'source_commit' => $source['commit'],
            'source_dirty' => $source['dirty'],
            'source_warning' => $source['warning'],
            'source_summary' => $source['summary'],
            'backend_commit' => $source['backend_commit'],
        ];
    }

    /**
     * Signs the built zip with the server's code-signing certificate (docs/strategy/SETUP_AND_PKI.md, "Agent code signing").
     * A host without a signer builds an unsigned agent (and says so) unless DMS_REQUIRE_SIGNED_BUILDS is set; a signer that runs
     * and fails, or a signature that does not verify, always fails the build.
     *
     * @return array{thumbprint:?string,log:string}
     */
    protected function signBuild(string $zipPath): array
    {
        try {
            $signed = app(\App\Services\Agent\AgentCodeSigner::class)->signZip($zipPath);

            return ['thumbprint' => $signed['thumbprint'], 'log' => 'Code signing: '.count($signed['files']).' DMS file(s) signed and verified with '.$signed['method'].' (certificate '.$signed['thumbprint'].').'."\n".$signed['log']];
        } catch (\App\Services\Agent\SignerUnavailableException $e) {
            if (config('dms.code_signing.require_signed_builds')) {
                throw new \RuntimeException('Signed builds are required (DMS_REQUIRE_SIGNED_BUILDS) but this server cannot sign: '.$e->getMessage());
            }

            return ['thumbprint' => null, 'log' => 'WARNING: the agent is NOT signed: '.$e->getMessage()];
        }
    }

    /**
     * Short text for AgentRelease.notes (column is 255 chars).
     */
    public static function releaseNote(string $prefix, array $build): string
    {
        $commit = $build['source_commit'] ?? null;
        if (! is_string($commit) || $commit === '') {
            return $prefix.' | source commit unknown (not a git checkout)';
        }

        return $prefix.' | source '.substr($commit, 0, 12).(! empty($build['source_dirty']) ? ' (dirty)' : '')
            .(! empty($build['source_warning']) ? ' | differs from backend HEAD' : '');
    }

    /**
     * @return array{commit:?string,dirty:?bool,backend_commit:?string,warning:?string,summary:string}
     */
    public function describeSource(string $agentRoot): array
    {
        $commit = $this->gitHead($agentRoot);
        $dirty = $commit !== null ? $this->gitDirty($agentRoot) : null;
        $backendCommit = $this->gitHead(base_path());
        $warning = null;

        if ($commit !== null && $backendCommit !== null && $commit !== $backendCommit) {
            $warning = 'agent source commit '.substr($commit, 0, 12).' differs from backend HEAD '.substr($backendCommit, 0, 12)
                .'; make sure the agent worktree ('.$agentRoot.') is up to date.';
        }

        $summary = $commit === null
            ? 'Agent source: '.$agentRoot.' (not a git repository; commit unknown)'
            : 'Agent source: '.$agentRoot.' @ '.$commit.($dirty ? ' (DIRTY: uncommitted changes)' : '');

        return ['commit' => $commit, 'dirty' => $dirty, 'backend_commit' => $backendCommit, 'warning' => $warning, 'summary' => $summary];
    }

    /** `git rev-parse HEAD` of a path that is the root of its own work tree, or null. Overridable in tests. */
    protected function gitHead(string $path): ?string
    {
        $out = $this->runGit($path, ['rev-parse', 'HEAD']);

        return $out !== null && preg_match('/^[0-9a-f]{40,64}$/', $out) === 1 ? $out : null;
    }

    protected function gitDirty(string $path): ?bool
    {
        $out = $this->runGit($path, ['status', '--porcelain']);

        return $out === null ? null : $out !== '';
    }

    protected function runGit(string $path, array $args): ?string
    {
        if (! is_dir($path)) {
            return null;
        }
        try {
            $process = new Process(array_merge(['git', '-C', $path], $args));
            $process->setTimeout(15);
            $process->run();
        } catch (\Throwable) {
            return null;
        }

        return $process->isSuccessful() ? trim($process->getOutput()) : null;
    }

    private function sanitizeToken(string $value, string $fallback): string
    {
        $sanitized = preg_replace('/[^0-9A-Za-z._-]+/', '-', trim($value)) ?? '';
        $sanitized = trim($sanitized, '-');
        return $sanitized !== '' ? $sanitized : $fallback;
    }

    /**
     * @return array<int,string>
     */
    private function agentRepositoryCandidates(): array
    {
        $configured = trim((string) config('dms.agent_build_repo_path', ''));
        $candidates = [];

        if ($configured !== '') {
            $candidates[] = $configured;
        }

        $repoRoot = realpath(base_path('..')) ?: dirname(base_path());
        $candidates[] = $repoRoot.DIRECTORY_SEPARATOR.'agent';
        $candidates[] = base_path('agent');
        $candidates[] = '/var/www/agent';

        $unique = [];
        foreach ($candidates as $candidate) {
            $normalized = rtrim((string) $candidate, DIRECTORY_SEPARATOR);
            if ($normalized === '' || in_array($normalized, $unique, true)) {
                continue;
            }
            $unique[] = $normalized;
        }

        return $unique;
    }

    private function resolveAgentRepositoryRoot(): ?string
    {
        foreach ($this->agentRepositoryCandidates() as $candidate) {
            $resolved = realpath($candidate);
            $path = $resolved !== false ? $resolved : $candidate;
            if (is_dir($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * The environment for the PowerShell build on a Windows server. Symfony Process passes only variables that are also in
     * $_SERVER; under php -S / artisan serve that is just the .env keys, so SystemRoot was missing and powershell.exe could not
     * start ("Loading managed Windows PowerShell failed with error 8009001d"). Only the Windows variables are passed: the
     * dashboard's .env values (APP_KEY, database password) never reach the build.
     *
     * @return array<string, string|false>
     */
    protected function windowsEnvironment(): array
    {
        $keep = ['SystemRoot', 'windir', 'SystemDrive', 'ComSpec', 'PATHEXT', 'Path', 'TEMP', 'TMP', 'USERPROFILE', 'USERNAME',
            'USERDOMAIN', 'COMPUTERNAME', 'ALLUSERSPROFILE', 'ProgramData', 'ProgramFiles', 'ProgramFiles(x86)', 'ProgramW6432',
            'CommonProgramFiles', 'CommonProgramFiles(x86)', 'CommonProgramW6432', 'APPDATA', 'LOCALAPPDATA', 'PUBLIC',
            'PSModulePath', 'NUMBER_OF_PROCESSORS', 'PROCESSOR_ARCHITECTURE', 'OS', 'HOMEDRIVE', 'HOMEPATH', 'DOTNET_ROOT'];
        $keepLower = array_map('strtolower', $keep);

        $env = [];
        foreach (array_merge($_SERVER, $_ENV, (array) getenv()) as $key => $value) {
            if (is_string($key) && is_string($value) && ! in_array(strtolower($key), $keepLower, true)) {
                $env[$key] = false;
            }
        }
        foreach ($keep as $name) {
            $value = getenv($name);
            if (is_string($value) && $value !== '') {
                $env[$name] = $value;
            }
        }
        if (! isset($env['SystemRoot'])) {
            $env['SystemRoot'] = $env['windir'] ?? $this->windowsDirectoryFromRegistry();
        }

        return array_filter($env, fn ($v) => $v !== null);
    }

    /** Last resort when the server process has no SystemRoot at all. */
    private function windowsDirectoryFromRegistry(): ?string
    {
        $out = (string) @shell_exec('reg query "HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion" /v SystemRoot 2>NUL');

        return preg_match('/SystemRoot\s+REG_\w+\s+(.+)/i', $out, $m) === 1 ? trim($m[1]) : null;
    }

    private function resolvePowerShellBinary(): ?string
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return 'powershell';
        }

        foreach (['pwsh', 'powershell'] as $binary) {
            $found = trim((string) @shell_exec('command -v '.escapeshellarg($binary).' 2>/dev/null'));
            if ($found !== '') {
                return $binary;
            }
        }

        return null;
    }
}
