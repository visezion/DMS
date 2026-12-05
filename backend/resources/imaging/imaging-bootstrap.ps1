<#
  DMS IMAGING BOOTSTRAP: runs once in a Windows that DMS just put on this PC (golden image deployment).

  Started two ways (whichever comes first wins, the other finds the lock and stops):
    * SetupComplete.cmd at the end of Windows setup (skipped by Windows when an OEM product key is used), and
    * the DMS\Bootstrap scheduled task (SYSTEM, at start-up) that the answer file registers with  -Register  in the specialize pass.

  It installs the DMS agent from the package staged next to it, with the one-time rebind token, so the PC enrols as the SAME device
  (name, groups, history), waits until the agent enrolled, then removes every secret it brought: the answer file (domain join data,
  one-time local password), the token, SetupComplete.cmd, the task and the stage folder. The agent itself reports the re-image result.
  Log: C:\DMSRecovery\logs\bootstrap.log
#>
param(
    [switch] $Register,
    [string] $Source = 'Task'
)

$ErrorActionPreference = 'Stop'
$here = Split-Path -Parent $MyInvocation.MyCommand.Path
$logDir = 'C:\DMSRecovery\logs'
New-Item -ItemType Directory -Force -Path $logDir | Out-Null
$log = Join-Path $logDir 'bootstrap.log'
function Log([string] $text) { Add-Content -LiteralPath $log -Value ("{0} [{1}] {2}" -f (Get-Date).ToString('s'), $Source, $text) }

if ($Register) {
    # Specialize pass (SYSTEM): a start-up task as the reliable path to the bootstrap.
    $action = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument ('-NoProfile -ExecutionPolicy Bypass -File "{0}" -Source Task' -f $MyInvocation.MyCommand.Path)
    $trigger = New-ScheduledTaskTrigger -AtStartup
    $principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
    $settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit (New-TimeSpan -Hours 2) -StartWhenAvailable
    Register-ScheduledTask -TaskPath '\DMS\' -TaskName 'Bootstrap' -Action $action -Trigger $trigger -Principal $principal -Settings $settings -Force | Out-Null
    Log 'registered the DMS\Bootstrap task'
    exit 0
}

$lockPath = Join-Path $here 'bootstrap.lock'
try { $lock = [System.IO.File]::Open($lockPath, 'OpenOrCreate', 'ReadWrite', 'None') } catch { Log 'another bootstrap is running; stopping'; exit 0 }

try {
    $configPath = Join-Path $here 'bootstrap-config.json'
    if (-not (Test-Path -LiteralPath $configPath)) { Log 'no bootstrap-config.json (already done?)'; exit 0 }
    $config = Get-Content -LiteralPath $configPath -Raw | ConvertFrom-Json
    $api = [string] $config.api_base_url
    Log "bootstrap for deployment $($config.deployment_id), server $api"

    if ($Source -eq 'Task') {
        # From the start-up task: wait until Windows setup is completely finished.
        for ($i = 0; $i -lt 360; $i++) {
            $state = (Get-ItemProperty -LiteralPath 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Setup\State' -ErrorAction SilentlyContinue).ImageState
            if ($state -eq 'IMAGE_STATE_COMPLETE') { break }
            Start-Sleep -Seconds 10
        }
    }

    # Wait for the network and the server (the PC may come up before DHCP/DNS settle). The keyset endpoint needs no authentication.
    $reachable = $false
    for ($i = 0; $i -lt 180 -and -not $reachable; $i++) {
        try { Invoke-WebRequest -UseBasicParsing -Uri ($api.TrimEnd('/') + '/device/keyset') -TimeoutSec 15 | Out-Null; $reachable = $true } catch { Start-Sleep -Seconds 10 }
    }
    if (-not $reachable) { Log 'the DMS server is not reachable; the task tries again at the next start'; exit 1 }

    $dataDir = 'C:\ProgramData\DMS'
    if (-not (Test-Path -LiteralPath (Join-Path $dataDir 'device-id.txt'))) {
        New-Item -ItemType Directory -Force -Path $dataDir | Out-Null
        Set-Content -LiteralPath (Join-Path $dataDir 'enrollment-token.txt') -Value ([string] $config.enrollment_token) -Encoding UTF8
        Set-Content -LiteralPath (Join-Path $dataDir 'api-base-url.txt') -Value $api -Encoding UTF8
        [Environment]::SetEnvironmentVariable('DMS_API_BASE_URL', $api, 'Machine')
        [Environment]::SetEnvironmentVariable('DMS_ENROLLMENT_TOKEN', [string] $config.enrollment_token, 'Machine')
        if ($config.lab_allow_http) { [Environment]::SetEnvironmentVariable('DMS_ALLOW_INSECURE_HTTP', 'true', 'Machine') }
        if ($config.trust_bundle_b64) { [System.IO.File]::WriteAllBytes((Join-Path $dataDir 'trust-bundle.json'), [Convert]::FromBase64String([string] $config.trust_bundle_b64)) }

        $package = Join-Path $here ([string] $config.package_file)
        if (-not (Test-Path -LiteralPath $package)) { Log "agent package missing: $package"; exit 1 }
        $actual = (Get-FileHash -LiteralPath $package -Algorithm SHA256).Hash.ToLowerInvariant()
        if ($actual -ne ([string] $config.package_sha256).ToLowerInvariant()) { Log "agent package hash mismatch ($actual); not installing"; exit 1 }

        $ext = [System.IO.Path]::GetExtension($package).ToLowerInvariant()
        Log "installing the DMS agent ($ext)"
        if ($ext -eq '.msi') {
            $p = Start-Process -FilePath 'msiexec.exe' -Wait -PassThru -ArgumentList "/i `"$package`" /qn /norestart"
        } elseif ($ext -eq '.exe') {
            $p = Start-Process -FilePath $package -Wait -PassThru -ArgumentList '/quiet /norestart'
        } elseif ($ext -eq '.zip') {
            $extract = Join-Path $env:TEMP 'dms-agent-install'
            Expand-Archive -LiteralPath $package -DestinationPath $extract -Force
            $p = Start-Process -FilePath 'powershell.exe' -Wait -PassThru -ArgumentList @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', (Join-Path $extract 'installer\windows-service-install.ps1'))
        } else {
            Log "unsupported agent package $ext"; exit 1
        }
        Log "installer exit $($p.ExitCode)"
    }

    # The agent enrols with the rebind token on its first start (same device record): wait for it.
    $enrolled = $false
    for ($i = 0; $i -lt 90 -and -not $enrolled; $i++) {
        $enrolled = Test-Path -LiteralPath (Join-Path $dataDir 'device-id.txt')
        if (-not $enrolled) { Start-Sleep -Seconds 10 }
    }
    if (-not $enrolled) { Log 'the agent has not enrolled yet; the task tries again at the next start'; exit 1 }
    Log 'the agent enrolled'

    # Windows recovery environment back on (bcdboot rebuilt the boot entries).
    try { & reagentc.exe /enable | Out-Null } catch { }

    # Remove every secret this deployment brought.
    foreach ($p in @('C:\Windows\Panther\unattend.xml', 'C:\Windows\Panther\Unattend\unattend.xml', 'C:\Windows\Setup\Scripts\SetupComplete.cmd', $configPath)) {
        if (Test-Path -LiteralPath $p) { Remove-Item -LiteralPath $p -Force -ErrorAction SilentlyContinue }
    }
    try { Unregister-ScheduledTask -TaskPath '\DMS\' -TaskName 'Bootstrap' -Confirm:$false -ErrorAction SilentlyContinue } catch { }
    Log 'secrets removed; done'
} finally {
    if ($lock) { $lock.Close() }
}

# The stage folder (answer file copy, package) goes last, after this script stopped reading it.
Start-Process -FilePath 'cmd.exe' -WindowStyle Hidden -ArgumentList '/c', ('timeout /t 5 /nobreak >nul & rd /s /q "{0}"' -f (Split-Path -Parent $here))
exit 0
