<#
  DMS on Windows: queue worker / scheduler supervisor (Windows counterpart of backend/scripts/runtime/queue-worker.sh and
  scheduler-worker.sh). Run by the "DmsQueue" and "DmsScheduler" Windows services (WinSW); not meant to be run by hand.
  It keeps `php artisan queue:work` (or `schedule:work`) alive, restarts it when it exits, and writes the same heartbeat file
  (<storage>\runtime\queue-heartbeat or scheduler-heartbeat, unix seconds, every 10 s) as the Linux scripts.
#>
param(
    [Parameter(Mandatory = $true)][ValidateSet('queue', 'scheduler')][string]$Kind,
    [Parameter(Mandatory = $true)][string]$PhpExe,
    [Parameter(Mandatory = $true)][string]$AppDir,
    [string]$Queues = 'default,health_compute,horizon'
)

$ErrorActionPreference = 'Stop'
if (-not (Test-Path -LiteralPath $PhpExe)) { throw "php.exe not found: $PhpExe" }

$storage = $env:LARAVEL_STORAGE_PATH
if ([string]::IsNullOrWhiteSpace($storage)) { $storage = Join-Path $AppDir 'storage' }
$runtimeDir = Join-Path $storage 'runtime'
if (-not (Test-Path -LiteralPath $runtimeDir)) { New-Item -ItemType Directory -Path $runtimeDir -Force | Out-Null }
$heartbeat = Join-Path $runtimeDir ($Kind + '-heartbeat')

function Write-Log([string]$Message) {
    Write-Output ('{0:u} {1}' -f (Get-Date), $Message)
}

function Write-Heartbeat {
    try {
        [System.IO.File]::WriteAllText($heartbeat, [string][DateTimeOffset]::UtcNow.ToUnixTimeSeconds())
    }
    catch { }
}

if ($Kind -eq 'queue') {
    # database queue (no Redis on Windows); --max-time recycles the worker hourly so memory never grows unbounded.
    $artisanArgs = 'artisan queue:work database --queue=' + $Queues + ' --sleep=1 --tries=3 --timeout=120 --max-time=3600'
}
else {
    $artisanArgs = 'artisan schedule:work'
}

while ($true) {
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $PhpExe
    $psi.Arguments = $artisanArgs
    $psi.WorkingDirectory = $AppDir
    $psi.UseShellExecute = $false
    $psi.CreateNoWindow = $true
    $proc = $null
    try {
        Write-Log "starting: php $artisanArgs"
        $proc = [System.Diagnostics.Process]::Start($psi)
        Write-Heartbeat
        while (-not $proc.WaitForExit(10000)) { Write-Heartbeat }
        Write-Log "php exited with code $($proc.ExitCode); restarting in 3 s"
    }
    catch {
        Write-Log "worker error: $($_.Exception.Message); retrying in 3 s"
    }
    finally {
        # Reached on a normal restart; if the service is being stopped WinSW ends this whole process tree anyway.
        if ($null -ne $proc) {
            try { if (-not $proc.HasExited) { $proc.Kill() } } catch { }
        }
    }
    Start-Sleep -Seconds 3
}
