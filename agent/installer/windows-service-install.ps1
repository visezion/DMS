param(
  [string]$ServiceName = "DMSAgent",
  [string]$InstallDir = "C:\Program Files\DMS Agent",
  [string]$SourceDir = "",
  # Golden image reference PC: install the agent sealed (no identity; it enrols only on PCs made from the image after sysprep).
  [switch]$Sealed,
  [string]$SealTokenFile = "",
  [string]$ApiBaseUrl = ""
)

Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

if ($Sealed) {
  if ([string]::IsNullOrWhiteSpace($SealTokenFile) -or -not (Test-Path -LiteralPath $SealTokenFile -PathType Leaf)) {
    throw "-Sealed needs -SealTokenFile with the image enrolment token (Windows images > Sealed agent in DMS)."
  }
  if (Test-Path -LiteralPath (Join-Path $env:ProgramData "DMS\device-id.txt")) {
    throw "This PC has an enrolled DMS agent. Seal it from the DMS dashboard (Windows images > Sealed agent > Seal a reference PC) instead; nothing was changed."
  }
}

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

# Integrity baseline (manifest + backup + update record) for the NEW files. The agent's tamper protection compares the installed files with
# it; a stale baseline made 1.7.0 "repair" itself back to 1.6.2 (finding E-lab-1), so a failure here is NOT swallowed any more: it aborts
# with a clear message. The Security folder is writable only by SYSTEM and Administrators (elevated): run this script as SYSTEM (the
# agent's update job does) or from an elevated administrator prompt. "Access is denied" means it ran without those rights.
$dmsRoot = Join-Path $env:ProgramData "DMS"
$securityRoot = Join-Path $dmsRoot "Security"
$backupRoot = Join-Path $securityRoot "backup"
try {
  $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
  $isSystem = $identity.IsSystem
  $isElevatedAdmin = (New-Object Security.Principal.WindowsPrincipal $identity).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
  if (-not ($isSystem -or $isElevatedAdmin)) {
    throw "must run as SYSTEM or an elevated administrator (current: $($identity.Name))"
  }

  New-Item -ItemType Directory -Force -Path $securityRoot | Out-Null
  # Make sure SYSTEM and Administrators can write (an earlier hardening may have removed everybody else, never these two).
  & icacls.exe $securityRoot /inheritance:r /grant:r "SYSTEM:(OI)(CI)(F)" "Administrators:(OI)(CI)(F)" | Out-Null

  $criticalFiles = @("Dms.Agent.Service.exe", "Dms.Agent.Service.dll", "Dms.Agent.Core.dll", "Dms.Freeze.Client.dll", "Dms.Freeze.Core.dll")
  $manifestFiles = [ordered]@{}
  $stagingRoot = "$backupRoot.new"
  if (Test-Path $stagingRoot) { Remove-Item -Recurse -Force $stagingRoot }
  New-Item -ItemType Directory -Force -Path $stagingRoot | Out-Null
  foreach ($name in $criticalFiles) {
    $path = Join-Path $InstallDir $name
    if (Test-Path -Path $path -PathType Leaf) {
      $manifestFiles[$name] = (Get-FileHash -Path $path -Algorithm SHA256).Hash.ToLowerInvariant()
      Copy-Item -Path $path -Destination (Join-Path $stagingRoot $name) -Force
    }
  }
  if ($manifestFiles.Count -eq 0) { throw "no critical files found in $InstallDir" }

  # The version of the installed agent (major.minor.build), the same normalisation the agent uses.
  $fv = (Get-Item $ExePath).VersionInfo
  $versionText = if ($fv.ProductVersion) { $fv.ProductVersion } else { $fv.FileVersion }
  $parsed = $null
  if (-not [version]::TryParse(($versionText -split '[+\- ]')[0], [ref]$parsed)) { throw "cannot read the agent version of $ExePath" }
  $version = "{0}.{1}.{2}" -f $parsed.Major, $parsed.Minor, [Math]::Max($parsed.Build, 0)

  # Update record (hash-chained, same text as IntegrityUpdateRecord.ChainText in the agent).
  $recordPath = Join-Path $securityRoot "update-record.json"
  $seq = 1; $prevChain = ""; $prevVersion = ""
  if (Test-Path $recordPath) {
    try {
      $old = Get-Content -Raw -Path $recordPath | ConvertFrom-Json
      $seq = [int64]$old.seq + 1; $prevChain = [string]$old.chain; $prevVersion = [string]$old.version
    } catch { }
  }
  $packageSha = if ($env:DMS_UPDATE_PACKAGE_SHA256) { $env:DMS_UPDATE_PACKAGE_SHA256.ToLowerInvariant() } else { "" }
  $chainText = "dms.update-record.v1`n$seq`n$version`n$packageSha`n$prevChain`n"
  $names = [string[]]@($manifestFiles.Keys)
  [Array]::Sort($names, [StringComparer]::Ordinal)
  foreach ($n in $names) { $chainText += "$n=$($manifestFiles[$n])`n" }
  $sha = [System.Security.Cryptography.SHA256]::Create()
  $chain = ([BitConverter]::ToString($sha.ComputeHash([Text.Encoding]::UTF8.GetBytes($chainText))) -replace '-', '').ToLowerInvariant()
  $record = [ordered]@{
    schema = "dms.update-record.v1"; seq = $seq; version = $version; previous_version = $prevVersion; package_sha256 = $packageSha
    recorded_at = [DateTimeOffset]::UtcNow.ToString("o"); files = $manifestFiles; prev_chain = $prevChain; chain = $chain
  }
  $utf8 = New-Object Text.UTF8Encoding($false)
  [IO.File]::WriteAllText("$recordPath.tmp", ($record | ConvertTo-Json -Depth 5), $utf8)
  Move-Item -Force "$recordPath.tmp" $recordPath

  # Backup first, manifest last (a crash in between leaves a record the agent can verify against).
  if (Test-Path $backupRoot) { Remove-Item -Recurse -Force $backupRoot }
  Move-Item -Force $stagingRoot $backupRoot
  $manifest = [ordered]@{
    schema = "dms.integrity-manifest.v2"; agent_version = $version
    updated_at = [DateTimeOffset]::UtcNow.ToString("o"); files = $manifestFiles
  }
  $manifestPath = Join-Path $securityRoot "integrity-manifest.json"
  [IO.File]::WriteAllText("$manifestPath.tmp", ($manifest | ConvertTo-Json -Depth 5), $utf8)
  Move-Item -Force "$manifestPath.tmp" $manifestPath
}
catch {
  throw "Unable to refresh the tamper integrity baseline (the agent would treat the new files as tampered): $($_.Exception.Message)"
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

if ($Sealed) {
  # Before the first start, so the service never enrols on this reference PC.
  $sealArgs = @("seal", "--token-file", $SealTokenFile)
  if (-not [string]::IsNullOrWhiteSpace($ApiBaseUrl)) { $sealArgs += @("--api-base-url", $ApiBaseUrl) }
  try {
    $sealOutput = & $ExePath @sealArgs | Out-String
    if ($LASTEXITCODE -ne 0) { throw "Sealing the agent failed: $sealOutput" }
    Write-Host $sealOutput
  }
  catch {
    # An unsealed agent must not start at the next boot of the reference PC (it would enrol this PC and take the image's identity):
    # disable the service and remove it, then report the failure.
    $sealFailure = $_.Exception.Message
    & sc.exe config $ServiceName start= disabled | Out-Null
    & sc.exe delete $ServiceName | Out-Null
    throw "The agent service was removed again because sealing failed: $sealFailure"
  }
}

Invoke-ScOrThrow -Arguments @("start", $ServiceName) -ErrorMessage "Failed to start service $ServiceName"
Wait-ForServiceRunning -Name $ServiceName -TimeoutSeconds 20

Write-Host "Service $ServiceName installed and started from $ExePath with auto-recovery enabled"
