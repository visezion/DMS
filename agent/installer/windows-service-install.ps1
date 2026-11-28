param(
  [string]$ServiceName = "DMSAgent",
  [string]$InstallDir = "C:\Program Files\DMS Agent",
  [string]$SourceDir = ""
)

Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

function Assert-AgentPackageLayout {
  param(
    [Parameter(Mandatory = $true)][string]$RootPath,
    [Parameter(Mandatory = $true)][string]$Label
  )

  $requiredFiles = @(
    "Dms.Agent.Service.exe",
    "Dms.Agent.Service.dll",
    "Dms.Agent.Core.dll",
    "Dms.Freeze.Client.dll",
    "Dms.Freeze.Core.dll",
    "Dms.Agent.Service.deps.json",
    "Dms.Agent.Service.runtimeconfig.json",
    "appsettings.json"
  )

  $runtimeProbeFiles = @("hostfxr.dll", "hostpolicy.dll", "coreclr.dll")
  $hasSelfContainedMarker = $runtimeProbeFiles | Where-Object { Test-Path (Join-Path $RootPath $_) -PathType Leaf }
  if ($hasSelfContainedMarker.Count -gt 0) {
    $requiredFiles += $runtimeProbeFiles
  }

  $missing = @()
  foreach ($name in $requiredFiles | Select-Object -Unique) {
    if (-not (Test-Path -Path (Join-Path $RootPath $name) -PathType Leaf)) {
      $missing += $name
    }
  }

  if ($missing.Count -gt 0) {
    throw "$Label is incomplete. Missing files: $($missing -join ', ')"
  }
}

function Wait-ForServiceRunning {
  param(
    [Parameter(Mandatory = $true)][string]$Name,
    [Parameter(Mandatory = $false)][int]$TimeoutSeconds = 20
  )

  $deadline = (Get-Date).AddSeconds([Math]::Max(1, $TimeoutSeconds))
  do {
    $service = Get-Service -Name $Name -ErrorAction SilentlyContinue
    if ($null -ne $service -and $service.Status -eq 'Running') {
      return
    }

    Start-Sleep -Milliseconds 500
  } while ((Get-Date) -lt $deadline)

  $service = Get-Service -Name $Name -ErrorAction SilentlyContinue
  if ($null -eq $service) {
    throw "Service $Name was not found after installation."
  }

  throw "Service $Name did not reach Running state. Current status: $($service.Status)"
}

function Invoke-AgentDiagnosticsOrThrow {
  param(
    [Parameter(Mandatory = $true)][string]$ExecutablePath
  )

  $output = & $ExecutablePath --diagnostics 2>&1
  $exitCode = $LASTEXITCODE
  if ($exitCode -ne 0) {
    $message = if ($output) { ($output | Out-String).Trim() } else { "no diagnostics output" }
    throw "Agent diagnostics failed before service registration. $message"
  }
}

$scriptDir = Split-Path -Path $PSCommandPath -Parent
if ([string]::IsNullOrWhiteSpace($SourceDir)) {
  $SourceDir = Join-Path (Split-Path -Path $scriptDir -Parent) "agent"
}

if (-not (Test-Path -Path $SourceDir -PathType Container)) {
  throw "Agent source directory not found: $SourceDir"
}

Assert-AgentPackageLayout -RootPath $SourceDir -Label "Agent source package"

$serviceCandidates = @($ServiceName, "DMS Agent") | Select-Object -Unique
foreach ($svc in $serviceCandidates) {
  $existing = Get-Service -Name $svc -ErrorAction SilentlyContinue
  if ($null -ne $existing) {
    try {
      if ($existing.Status -ne 'Stopped') {
        Stop-Service -Name $svc -Force -ErrorAction SilentlyContinue
      }
    }
    catch {
      # Continue with sc delete fallback.
    }
    sc.exe delete $svc | Out-Null
    Start-Sleep -Seconds 1
  }
}

function Invoke-ScOrThrow {
  param(
    [Parameter(Mandatory = $true)][string[]]$Arguments,
    [Parameter(Mandatory = $true)][string]$ErrorMessage
  )

  & sc.exe @Arguments | Out-Null
  if ($LASTEXITCODE -ne 0) {
    throw "$ErrorMessage (exit code $LASTEXITCODE)"
  }
}

New-Item -ItemType Directory -Force -Path $InstallDir | Out-Null
Copy-Item -Path (Join-Path $SourceDir "*") -Destination $InstallDir -Recurse -Force
Assert-AgentPackageLayout -RootPath $InstallDir -Label "Installed agent package"

$ExePath = Join-Path $InstallDir "Dms.Agent.Service.exe"
if (-not (Test-Path -Path $ExePath -PathType Leaf)) {
  throw "Agent executable not found after copy: $ExePath"
}

Invoke-AgentDiagnosticsOrThrow -ExecutablePath $ExePath

try {
  $dmsRoot = Join-Path $env:ProgramData "DMS"
  $securityRoot = Join-Path $dmsRoot "Security"
  $backupRoot = Join-Path $securityRoot "backup"
  New-Item -ItemType Directory -Force -Path $securityRoot | Out-Null
  New-Item -ItemType Directory -Force -Path $backupRoot | Out-Null

  $criticalFiles = @("Dms.Agent.Service.exe", "Dms.Agent.Service.dll", "Dms.Agent.Core.dll", "Dms.Freeze.Client.dll", "Dms.Freeze.Core.dll")
  $manifestFiles = @{}
  foreach ($name in $criticalFiles) {
    $path = Join-Path $InstallDir $name
    if (Test-Path -Path $path -PathType Leaf) {
      $hash = (Get-FileHash -Path $path -Algorithm SHA256).Hash.ToLowerInvariant()
      $manifestFiles[$name] = $hash
      Copy-Item -Path $path -Destination (Join-Path $backupRoot $name) -Force
    }
  }

  $manifest = @{
    schema = "dms.integrity-manifest.v1"
    updated_at = [DateTimeOffset]::UtcNow.ToString("o")
    files = $manifestFiles
  }
  $manifest | ConvertTo-Json -Depth 5 | Set-Content -Path (Join-Path $securityRoot "integrity-manifest.json") -Encoding UTF8
}
catch {
  Write-Warning "Unable to refresh tamper integrity baseline: $($_.Exception.Message)"
}

try {
  $sensitivePaths = @(
    (Join-Path $env:ProgramData "DMS\enrollment-token.txt"),
    (Join-Path $env:ProgramData "DMS\device-id.txt"),
    (Join-Path $env:ProgramData "DMS\device-hmac-secret.txt"),
    (Join-Path $env:ProgramData "DMS\api-base-url.txt"),
    (Join-Path $env:ProgramData "DMS\Security")
  )
  foreach ($item in $sensitivePaths) {
    if (Test-Path -Path $item) {
      & icacls.exe $item /inheritance:r /grant:r "SYSTEM:(F)" "Administrators:(F)" | Out-Null
    }
  }
}
catch {
  Write-Warning "Unable to apply ACL hardening: $($_.Exception.Message)"
}

Invoke-ScOrThrow -Arguments @("create", $ServiceName, "binPath=", "`"$ExePath`"", "start=", "auto") -ErrorMessage "Failed to create service $ServiceName"
Invoke-ScOrThrow -Arguments @("description", $ServiceName, "DMS endpoint management agent") -ErrorMessage "Failed to set service description for $ServiceName"
Invoke-ScOrThrow -Arguments @("config", $ServiceName, "obj=", "LocalSystem") -ErrorMessage "Failed to set service account to LocalSystem for $ServiceName"

# Hardening for reliability: start on boot and restart automatically after failures.
Invoke-ScOrThrow -Arguments @("config", $ServiceName, "start=", "delayed-auto") -ErrorMessage "Failed to configure delayed auto-start for $ServiceName"
Invoke-ScOrThrow -Arguments @("failure", $ServiceName, "reset=", "86400", "actions=", "restart/60000/restart/120000/restart/300000") -ErrorMessage "Failed to set service recovery actions for $ServiceName"
Invoke-ScOrThrow -Arguments @("failureflag", $ServiceName, "1") -ErrorMessage "Failed to set service failure flag for $ServiceName"

Invoke-ScOrThrow -Arguments @("start", $ServiceName) -ErrorMessage "Failed to start service $ServiceName"
Wait-ForServiceRunning -Name $ServiceName -TimeoutSeconds 20

Write-Host "Service $ServiceName installed and started from $ExePath with auto-recovery enabled"
