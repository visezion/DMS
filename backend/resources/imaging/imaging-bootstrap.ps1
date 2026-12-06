<#
  DMS IMAGING BOOTSTRAP: runs once in a Windows that DMS just put on this PC (golden image deployment).

  Started two ways (whichever comes first wins, the other finds the lock and stops):
    * SetupComplete.cmd at the end of Windows setup (skipped by Windows when an OEM product key is used). It only starts the work detached
      (the DMS\Bootstrap task, or a hidden PowerShell) and returns at once, so the first logon is never held up, and
    * the DMS\Bootstrap scheduled task (SYSTEM, at start-up and every 15 minutes) that the answer file registers with  -Register  in the
      specialize pass.

  It installs the DMS agent from the package staged next to it, with the one-time rebind token, so the PC enrols as the SAME device
  (name, groups, history), waits until the agent enrolled, then removes every secret it brought: the answer file (domain join data,
  one-time local password) and its copy, the token, SetupComplete.cmd, the task and the stage folder. The agent itself reports the re-image result.
  When it cannot finish (server unreachable, installer failing) it tries again every 15 minutes, and 24 hours after its first run it
  removes those secrets anyway (the enrolment token expires after 72 hours on the server).
  Log: C:\DMSRecovery\logs\bootstrap.log
#>
param(
    [switch] $Register,
    [string] $Source = 'Task'
)

$ErrorActionPreference = 'Stop'
$here = Split-Path -Parent $MyInvocation.MyCommand.Path
$self = $MyInvocation.MyCommand.Path
$logDir = 'C:\DMSRecovery\logs'
New-Item -ItemType Directory -Force -Path $logDir | Out-Null
$log = Join-Path $logDir 'bootstrap.log'
$statePath = 'C:\DMSRecovery\bootstrap-state.json'
$giveUpAfter = New-TimeSpan -Hours 24
function Log([string] $text) { Add-Content -LiteralPath $log -Value ("{0} [{1}] {2}" -f (Get-Date).ToString('s'), $Source, $text) }

# Everything the deployment brought that must not stay on the PC. The enrolment token (environment variable and file) goes only when
# -Token is given: after the enrolment it is spent; when giving up, an installed agent may still need it until the server expires it.
function Remove-Secrets([switch] $Token) {
    foreach ($p in @('C:\Windows\Panther\unattend.xml', 'C:\Windows\Panther\Unattend\unattend.xml', 'C:\Windows\Panther\unattend-original.xml', 'C:\Windows\Setup\Scripts\SetupComplete.cmd', (Join-Path $here 'bootstrap-config.json'))) {
        if (Test-Path -LiteralPath $p) { Remove-Item -LiteralPath $p -Force -ErrorAction SilentlyContinue }
    }
    if ($Token) {
        try { [Environment]::SetEnvironmentVariable('DMS_ENROLLMENT_TOKEN', $null, 'Machine') } catch { }
        $tokenFile = 'C:\ProgramData\DMS\enrollment-token.txt'
        if (Test-Path -LiteralPath $tokenFile) { Remove-Item -LiteralPath $tokenFile -Force -ErrorAction SilentlyContinue }
    }
    try { Unregister-ScheduledTask -TaskPath '\DMS\' -TaskName 'Bootstrap' -Confirm:$false -ErrorAction SilentlyContinue } catch { }
}

# The stage folder (answer file copy, package) goes last, after this script stopped reading it. Only a folder named "stage" in
# \DMSRecovery is ever removed. (ping is the delay: "timeout" fails without a console.)
function Start-StageCleanup {
    $stage = Split-Path -Parent $here
    if ((Split-Path -Leaf $stage) -ne 'stage' -or (Split-Path -Leaf (Split-Path -Parent $stage)) -ne 'DMSRecovery') {
        Log "not removing '$stage': it is not the DMSRecovery\stage folder"
        return
    }
    Start-Process -FilePath 'cmd.exe' -WindowStyle Hidden -ArgumentList '/c', ('ping -n 6 127.0.0.1 >nul & rd /s /q "{0}"' -f $stage)
}

if ($Register) {
    # Specialize pass (SYSTEM): a start-up task, repeated every 15 minutes, as the reliable path to the bootstrap.
    $action = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument ('-NoProfile -ExecutionPolicy Bypass -File "{0}" -Source Task' -f $self)
    $atStartup = New-ScheduledTaskTrigger -AtStartup
    $repeat = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(15) -RepetitionInterval (New-TimeSpan -Minutes 15) -RepetitionDuration (New-TimeSpan -Days 3)
    $principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
    $settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit (New-TimeSpan -Hours 2) -StartWhenAvailable -MultipleInstances IgnoreNew
    Register-ScheduledTask -TaskPath '\DMS\' -TaskName 'Bootstrap' -Action $action -Trigger @($atStartup, $repeat) -Principal $principal -Settings $settings -Force | Out-Null
    Log 'registered the DMS\Bootstrap task (at start-up and every 15 minutes)'
    exit 0
}

if ($Source -eq 'SetupComplete') {
    # SetupComplete.cmd blocks the first logon until it returns: start the work detached and return at once.
    $started = $false
    try {
        $s = Start-Process -FilePath 'schtasks.exe' -ArgumentList '/run', '/tn', '\DMS\Bootstrap' -WindowStyle Hidden -Wait -PassThru
        $started = ($s.ExitCode -eq 0)
    } catch { }
    if (-not $started) {
        Start-Process -FilePath 'powershell.exe' -WindowStyle Hidden -ArgumentList @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $self, '-Source', 'Detached')
    }
    Log ('started the bootstrap detached (' + $(if ($started) { 'scheduled task' } else { 'hidden PowerShell' }) + ')')
    exit 0
}

$lockPath = Join-Path $here 'bootstrap.lock'
try { $lock = [System.IO.File]::Open($lockPath, 'OpenOrCreate', 'ReadWrite', 'None') } catch { Log 'another bootstrap is running; stopping'; exit 0 }

try {
    $configPath = Join-Path $here 'bootstrap-config.json'
    if (-not (Test-Path -LiteralPath $configPath)) { Log 'no bootstrap-config.json (already done?)'; exit 0 }

    # The first run starts the clock: after 24 hours the secrets go even though the agent is not enrolled.
    $firstRun = Get-Date
    if (Test-Path -LiteralPath $statePath) {
        try { $firstRun = [datetime]::Parse((Get-Content -LiteralPath $statePath -Raw | ConvertFrom-Json).first_run, [Globalization.CultureInfo]::InvariantCulture, [Globalization.DateTimeStyles]::RoundtripKind) } catch { }
    } else {
        try { Set-Content -LiteralPath $statePath -Value (@{ first_run = $firstRun.ToString('o') } | ConvertTo-Json) -Encoding UTF8 } catch { }
    }
    if (((Get-Date) - $firstRun) -gt $giveUpAfter) {
        Log 'giving up: 24 hours after the first run the agent is still not enrolled; removing the answer file, the configuration and the stage folder'
        Remove-Secrets
        Start-StageCleanup
        exit 0
    }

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
    if (-not $reachable) { Log 'the DMS server is not reachable; the task tries again in 15 minutes'; exit 1 }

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
    if (-not $enrolled) { Log 'the agent has not enrolled yet; the task tries again in 15 minutes'; exit 1 }
    Log 'the agent enrolled'

    # Windows recovery environment back on (bcdboot rebuilt the boot entries).
    try { & reagentc.exe /enable | Out-Null } catch { }

    # Remove every secret this deployment brought, the spent enrolment token included (the agent keeps api-base-url).
    Remove-Secrets -Token
    try { Remove-Item -LiteralPath $statePath -Force -ErrorAction SilentlyContinue } catch { }
    Log 'secrets removed; done'
} finally {
    if ($lock) { $lock.Close() }
}

Start-StageCleanup
exit 0
