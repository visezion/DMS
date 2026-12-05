<#
  DMS RECOVERY LOADER (WinPE side). Built into boot.wim by `dmsfreeze recovery build-winpe`; startnet.cmd starts it after wpeinit.

  It finds the pending request on a fixed disk (<drive>:\DMSRecovery\pending-op.json) and runs the runner the engine staged with that
  request (\DMSRecovery\runner\dms-recovery-runner.ps1) when its SHA-256 equals the request's runner_sha256, so a runner fix ships with
  an engine release instead of a WinPE rebuild. A staged runner with another hash is a changed file: nothing is run and nothing is
  touched. Requests from older engines (no runner_sha256) use the runner built into this WinPE.

  It never leaves a PC waiting at a prompt: with no request (or no readable disk, for example a storage driver missing from WinPE) it
  restarts after two minutes. Press a key during the countdown for the command prompt.
#>
$ErrorActionPreference = 'Stop'
$builtIn = Join-Path $env:SystemRoot 'System32\DMS\dms-recovery-runner.ps1'

function Find-HostRoot {
    foreach ($drive in [System.IO.DriveInfo]::GetDrives()) {
        if ($drive.DriveType -ne 'Fixed' -or -not $drive.IsReady) { continue }
        if (Test-Path -LiteralPath (Join-Path $drive.Name 'DMSRecovery\pending-op.json')) { return $drive.Name }
    }
    return $null
}

function Restart-AfterCountdown([string] $why, [int] $seconds = 120) {
    Write-Host ''
    Write-Host "DMS recovery: $why"
    Write-Host "Restarting in $seconds seconds. Press any key for the command prompt instead."
    for ($i = $seconds; $i -gt 0; $i--) {
        if ([Console]::KeyAvailable) { [void][Console]::ReadKey($true); Write-Host 'Staying at the command prompt. Restart with: wpeutil reboot'; exit 0 }
        Start-Sleep -Seconds 1
    }
    wpeutil reboot
    exit 0
}

function Find-KitRoot {
    foreach ($drive in [System.IO.DriveInfo]::GetDrives()) {
        if (-not $drive.IsReady) { continue }
        if (Test-Path -LiteralPath (Join-Path $drive.Name 'DMSKit\kit.json')) { return $drive.Name }
    }
    return $null
}

# Storage drivers can appear a few seconds after wpeinit: look a few times before giving up.
$hostRoot = Find-HostRoot
for ($i = 0; $i -lt 6 -and $null -eq $hostRoot; $i++) { Start-Sleep -Seconds 5; $hostRoot = Find-HostRoot }
if ($null -eq $hostRoot) {
    # Booted from a DMS USB imaging kit (bare metal): the runner built into this WinPE images the PC from the stick.
    $kitRoot = Find-KitRoot
    if ($null -ne $kitRoot -and (Test-Path -LiteralPath $builtIn)) {
        & powershell.exe -NoProfile -ExecutionPolicy Bypass -File $builtIn -KitRoot $kitRoot
        exit $LASTEXITCODE
    }
    Restart-AfterCountdown 'no recovery request found on any fixed disk (no request, BitLocker locked, or the disk controller needs a driver this WinPE does not have).'
}

try {
    $pending = Get-Content -LiteralPath (Join-Path $hostRoot 'DMSRecovery\pending-op.json') -Raw | ConvertFrom-Json
} catch {
    Restart-AfterCountdown "the recovery request cannot be read: $($_.Exception.Message)"
}

$runner = $builtIn
$expected = [string] $pending.runner_sha256
if ($expected) {
    $staged = Join-Path $hostRoot 'DMSRecovery\runner\dms-recovery-runner.ps1'
    if (-not (Test-Path -LiteralPath $staged)) { Restart-AfterCountdown 'the request names a runner that is not on the disk. Nothing was changed.' }
    $actual = (Get-FileHash -LiteralPath $staged -Algorithm SHA256).Hash.ToLowerInvariant()
    if ($actual -ne $expected.ToLowerInvariant()) { Restart-AfterCountdown "the staged runner was changed (SHA-256 $actual). Nothing was changed." }
    $runner = $staged
}
if (-not (Test-Path -LiteralPath $runner)) { Restart-AfterCountdown 'this WinPE has no recovery runner. Nothing was changed.' }

& powershell.exe -NoProfile -ExecutionPolicy Bypass -File $runner -HostRoot $hostRoot
exit $LASTEXITCODE
