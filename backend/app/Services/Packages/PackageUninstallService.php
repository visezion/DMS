<?php

namespace App\Services\Packages;

use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\PackageModel;
use App\Models\PackageVersion;
use Illuminate\Support\Str;

class PackageUninstallService
{
    public function queueUninstallForInstalledDevices(array $versions, ?int $createdBy): int
    {
        $count = 0;
        foreach ($versions as $version) {
            if (! $version instanceof PackageVersion) {
                continue;
            }
            $package = PackageModel::query()->find($version->package_id);
            if (! $package) {
                continue;
            }
            $deviceIds = $this->installedDeviceIdsForPackageVersion($version->id);
            foreach ($deviceIds as $deviceId) {
                $queued = $this->queueUninstallForDeviceAndVersion($deviceId, $version, $package, $createdBy, 100);
                if ((bool) ($queued['queued'] ?? false)) {
                    $count++;
                }
            }
        }

        return $count;
    }

    private function installedDeviceIdsForPackageVersion(string $packageVersionId): array
    {
        $jobs = DmsJob::query()
            ->whereIn('job_type', ['install_package', 'install_msi', 'install_exe', 'install_custom', 'install_archive', 'uninstall_package', 'uninstall_msi', 'uninstall_exe', 'uninstall_archive'])
            ->get(['id', 'payload']);

        $matchingJobs = $jobs
            ->filter(function (DmsJob $job) use ($packageVersionId) {
                $payload = is_array($job->payload) ? $job->payload : [];
                return (string) ($payload['package_version_id'] ?? '') === $packageVersionId;
            });
        $jobIds = $matchingJobs->pluck('id')->values();

        if ($jobIds->isEmpty()) {
            return [];
        }

        $jobTypeById = $matchingJobs
            ->mapWithKeys(fn (DmsJob $job) => [(string) $job->id => (string) $job->job_type]);

        $runs = JobRun::query()
            ->whereIn('job_id', $jobIds)
            ->orderByDesc('updated_at')
            ->orderByDesc('created_at')
            ->get(['job_id', 'device_id', 'status']);

        $installedByDevice = [];
        foreach ($runs as $run) {
            $deviceId = (string) ($run->device_id ?? '');
            if ($deviceId === '' || array_key_exists($deviceId, $installedByDevice)) {
                continue;
            }

            $jobType = (string) ($jobTypeById[(string) ($run->job_id ?? '')] ?? '');
            $status = strtolower((string) ($run->status ?? ''));
            $isInstall = in_array($jobType, ['install_package', 'install_msi', 'install_exe', 'install_custom', 'install_archive'], true);
            $isUninstall = in_array($jobType, ['uninstall_package', 'uninstall_msi', 'uninstall_exe', 'uninstall_archive'], true);

            if ($isUninstall && $status === 'success') {
                $installedByDevice[$deviceId] = false;
                continue;
            }
            if ($isInstall && $status === 'success') {
                $installedByDevice[$deviceId] = true;
                continue;
            }
        }

        return collect($installedByDevice)
            ->filter(fn ($installed) => $installed === true)
            ->keys()
            ->values()
            ->all();
    }

    public function installedPackageVersionIdsForDevice(string $deviceId): array
    {
        $jobs = DmsJob::query()
            ->whereIn('job_type', ['install_package', 'install_msi', 'install_exe', 'install_custom', 'install_archive', 'uninstall_package', 'uninstall_msi', 'uninstall_exe', 'uninstall_archive'])
            ->get(['id', 'job_type', 'payload']);

        if ($jobs->isEmpty()) {
            return [];
        }

        $jobById = $jobs->mapWithKeys(function (DmsJob $job) {
            $payload = is_array($job->payload) ? $job->payload : [];
            return [(string) $job->id => [
                'job_type' => (string) $job->job_type,
                'package_version_id' => (string) ($payload['package_version_id'] ?? ''),
            ]];
        });

        $runs = JobRun::query()
            ->where('device_id', $deviceId)
            ->whereIn('job_id', $jobById->keys()->values())
            ->orderByDesc('updated_at')
            ->orderByDesc('created_at')
            ->get(['job_id', 'status']);

        $installedByVersion = [];
        foreach ($runs as $run) {
            $meta = $jobById[(string) ($run->job_id ?? '')] ?? null;
            if (! is_array($meta)) {
                continue;
            }

            $versionId = (string) ($meta['package_version_id'] ?? '');
            if ($versionId === '' || array_key_exists($versionId, $installedByVersion)) {
                continue;
            }

            $jobType = (string) ($meta['job_type'] ?? '');
            $status = strtolower((string) ($run->status ?? ''));
            $isInstall = in_array($jobType, ['install_package', 'install_msi', 'install_exe', 'install_custom', 'install_archive'], true);
            $isUninstall = in_array($jobType, ['uninstall_package', 'uninstall_msi', 'uninstall_exe', 'uninstall_archive'], true);

            if ($isUninstall && $status === 'success') {
                $installedByVersion[$versionId] = false;
                continue;
            }
            if ($isInstall && $status === 'success') {
                $installedByVersion[$versionId] = true;
                continue;
            }
        }

        return collect($installedByVersion)
            ->filter(fn ($installed) => $installed === true)
            ->keys()
            ->values()
            ->all();
    }

    public function queueUninstallForDeviceAndVersion(string $deviceId, PackageVersion $version, PackageModel $package, ?int $createdBy, int $priority = 100): array
    {
        $installArgs = is_array($version->install_args) ? $version->install_args : [];
        $uninstallArgs = is_array($version->uninstall_args) ? $version->uninstall_args : [];
        $detection = is_array($version->detection_rules) ? $version->detection_rules : [];

        $jobType = '';
        $payload = [
            'package_id' => $package->id,
            'package_version_id' => $version->id,
        ];

        // The agent checks with the detection rule that the app is really gone after the uninstaller reported success.
        $agentDetection = PackagePayloadBuilder::normalizeDetectionRule($detection);
        if ($agentDetection !== null) {
            $payload['detection'] = $agentDetection;
        }

        $vendorCommand = trim((string) ($uninstallArgs['uninstall_command'] ?? ''));
        if ($package->package_type === 'winget' && $vendorCommand !== '') {
            // A winget app whose own silent uninstall is more reliable than winget's (catalog: the Mozilla apps, which winget reported as
            // uninstalled while they stayed on a lab PC).
            $jobType = 'uninstall_exe';
            $payload['command'] = $vendorCommand;
        } elseif ($package->package_type === 'winget') {
            $wingetId = (string) ($uninstallArgs['winget_id'] ?? ($installArgs['winget_id'] ?? $package->slug));
            if ($wingetId === '') {
                return ['queued' => false, 'error' => 'Uninstall failed: winget_id is missing in uninstall args and package slug is empty.'];
            }
            $jobType = 'uninstall_package';
            $payload['winget_id'] = $wingetId;
            $payload += PackagePayloadBuilder::wingetOptions(is_array($installArgs ?? null) ? $installArgs : [], true);
        } elseif ($package->package_type === 'msi') {
            $productCode = (string) ($uninstallArgs['product_code'] ?? (($detection['type'] ?? '') === 'product_code' ? ($detection['product_code'] ?? $detection['value'] ?? '') : ''));
            if ($productCode === '') {
                return ['queued' => false, 'error' => 'MSI uninstall requires uninstall_args_json {"product_code":"{GUID}"} or detection type product_code.'];
            }
            $jobType = 'uninstall_msi';
            $payload['product_code'] = $productCode;
            $payload['msi_args'] = (string) ($uninstallArgs['msi_args'] ?? '/qn /norestart');
        } elseif ($package->package_type === 'archive_bundle') {
            $removePath = trim((string) (
                $uninstallArgs['remove_path']
                ?? $uninstallArgs['remove_dir']
                ?? $uninstallArgs['target_path']
                ?? $installArgs['extract_to']
                ?? $installArgs['target_dir']
                ?? $installArgs['install_dir']
                ?? ''
            ));
            $command = trim((string) (
                $uninstallArgs['command']
                ?? $uninstallArgs['uninstall_command']
                ?? $uninstallArgs['cmd']
                ?? $uninstallArgs['script']
                ?? $installArgs['uninstall_command']
                ?? $installArgs['command_uninstall']
                ?? ''
            ));
            if ($removePath === '' && $command === '') {
                return ['queued' => false, 'error' => 'Archive uninstall requires remove_path and/or uninstall command.'];
            }
            $jobType = 'uninstall_archive';
            if ($removePath !== '') {
                $payload['remove_path'] = $removePath;
            }
            if ($command !== '') {
                $payload['command'] = $command;
            }
        } else {
            $command = trim((string) (
                $uninstallArgs['command']
                ?? $uninstallArgs['uninstall_command']
                ?? $uninstallArgs['cmd']
                ?? $uninstallArgs['script']
                ?? $installArgs['uninstall_command']
                ?? $installArgs['command_uninstall']
                ?? ''
            ));
            if ($command === '') {
                $command = $this->buildInferredExeUninstallCommand($package, $version);
            }
            if ($command === '') {
                return ['queued' => false, 'error' => 'EXE/custom uninstall requires an uninstall command. Supported keys: uninstall_args.command, uninstall_args.uninstall_command, uninstall_args.cmd, uninstall_args.script, install_args.uninstall_command, install_args.command_uninstall.'];
            }
            $jobType = 'uninstall_exe';
            $payload['command'] = $command;
        }

        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(),
            'job_type' => $jobType,
            'status' => 'queued',
            'priority' => $priority,
            'payload' => $payload,
            'target_type' => 'device',
            'target_id' => $deviceId,
            'created_by' => $createdBy,
        ]);

        JobRun::query()->create([
            'id' => (string) Str::uuid(),
            'job_id' => $job->id,
            'device_id' => $deviceId,
            'status' => 'pending',
            'next_retry_at' => null,
        ]);

        return [
            'queued' => true,
            'job_id' => $job->id,
            'job_type' => $jobType,
        ];
    }

    private function buildInferredExeUninstallCommand(PackageModel $package, PackageVersion $version): string
    {
        $packageName = trim((string) ($package->name ?? ''));
        if ($packageName === '') {
            return '';
        }

        $escapedName = str_replace("'", "''", $packageName);
        $fallback = <<<'POWERSHELL'
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "$ErrorActionPreference='Stop'; $name='%s'; $roots=@('HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\*','HKLM:\SOFTWARE\WOW6432Node\Microsoft\Windows\CurrentVersion\Uninstall\*'); $app=Get-ItemProperty $roots -ErrorAction SilentlyContinue | Where-Object { $_.DisplayName -like ('*'+$name+'*') -and -not [string]::IsNullOrWhiteSpace($_.UninstallString) } | Select-Object -First 1; if(-not $app){ throw 'UninstallString not found for package'; }; $cmd=$app.UninstallString; if($cmd -match '(?i)msiexec(\.exe)?\s'){ if($cmd -notmatch '(?i)\s(/x|/uninstall)\s'){ $cmd='msiexec.exe /x ' + ($app.PSChildName) + ' /qn /norestart'; }; if($cmd -notmatch '(?i)\s/qn\b'){ $cmd += ' /qn'; }; if($cmd -notmatch '(?i)\s/norestart\b'){ $cmd += ' /norestart'; }; }; Start-Process -FilePath 'cmd.exe' -ArgumentList ('/c ' + $cmd) -Wait -NoNewWindow; if($LASTEXITCODE -ne 0 -and $LASTEXITCODE -ne 3010){ exit $LASTEXITCODE }"
POWERSHELL;

        return sprintf($fallback, $escapedName);
    }
}
