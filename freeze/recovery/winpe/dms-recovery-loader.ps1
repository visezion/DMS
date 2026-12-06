<#
  DMS RECOVERY LOADER (WinPE side). Built into boot.wim by `dmsfreeze recovery build-winpe`; startnet.cmd starts it after wpeinit.

  It finds the pending request on a fixed disk (<drive>:\DMSRecovery\pending-op.json) and runs the runner the engine staged with that
  request (\DMSRecovery\runner\dms-recovery-runner.ps1) when its SHA-256 equals the request's runner_sha256, so a runner fix ships with
  an engine release instead of a WinPE rebuild. A staged runner with another hash is a changed file: nothing is run and nothing is
  touched. Requests from older engines (no runner_sha256) use the runner built into this WinPE.

  The request must be unambiguous: when several fixed volumes carry a pending-op.json, or the request records the serial number of the
  volume it was written on (host_volume_serial) and the volume found has another one, nothing is run and nothing is changed (the reason
  is appended to \DMSRecovery\logs\loader.log). A request without the field (older engine) is accepted.

  It never leaves a PC waiting at a prompt: with no request (or no readable disk, for example a storage driver missing from WinPE), a
  refused request or any crash it restarts after two minutes. Press a key during the countdown for the command prompt. The one
  exception is the runner's own deliberate stop (exit code 42, for example after three failed re-image attempts).
#>
$ErrorActionPreference = 'Stop'
$builtIn = Join-Path $env:SystemRoot 'System32\DMS\dms-recovery-runner.ps1'

# Fixed volumes that carry a request.
function Find-HostRoots {
    $found = @()
    foreach ($drive in [System.IO.DriveInfo]::GetDrives()) {
        if ($drive.DriveType -ne 'Fixed' -or -not $drive.IsReady) { continue }
        if (Test-Path -LiteralPath (Join-Path $drive.Name 'DMSRecovery\pending-op.json')) { $found += $drive.Name }
    }
    return $found
}

function Write-LoaderLog([string] $root, [string] $text) {
    try {
        $dir = Join-Path $root 'DMSRecovery\logs'
        New-Item -ItemType Directory -Force -Path $dir | Out-Null
        Add-Content -LiteralPath (Join-Path $dir 'loader.log') -Value ("{0} {1}" -f (Get-Date).ToString('s'), $text)
    } catch { }
}

# The volume serial number (lower case hex) from fsutil, or $null.
function Get-VolumeSerial([string] $drive) {
    $out = & fsutil.exe fsinfo volumeinfo $drive.Substring(0, 2) 2>&1 | ForEach-Object { if ($_ -is [System.Management.Automation.ErrorRecord]) { $_.Exception.Message } else { $_ } } | Out-String
    if ($LASTEXITCODE -eq 0 -and $out -match '0x([0-9a-fA-F]{4,16})') { return $Matches[1].ToLowerInvariant() }
    return $null
}

function Restart-AfterCountdown([string] $why, [int] $seconds = 120) {
    Write-Host ''
    Write-Host "DMS recovery: $why"
    Write-Host "Restarting in $seconds seconds. Press any key for the command prompt instead."
    for ($i = $seconds; $i -gt 0; $i--) {
        $key = $false
        try { $key = [Console]::KeyAvailable } catch { }
        if ($key) { [void][Console]::ReadKey($true); Write-Host 'Staying at the command prompt. Restart with: wpeutil reboot'; exit 0 }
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

try {
    # Storage drivers can appear a few seconds after wpeinit: look a few times before giving up.
    $hostRoots = @(Find-HostRoots)
    for ($i = 0; $i -lt 6 -and $hostRoots.Count -eq 0; $i++) { Start-Sleep -Seconds 5; $hostRoots = @(Find-HostRoots) }
    if ($hostRoots.Count -eq 0) {
        # Booted from a DMS USB imaging kit (bare metal): the runner built into this WinPE images the PC from the stick.
        $kitRoot = Find-KitRoot
        if ($null -ne $kitRoot -and (Test-Path -LiteralPath $builtIn)) {
            & powershell.exe -NoProfile -ExecutionPolicy Bypass -File $builtIn -KitRoot $kitRoot
            $code = $LASTEXITCODE
            if ($code -eq 0 -or $code -eq 42) { exit $code }
            Restart-AfterCountdown "the imaging runner ended unexpectedly (exit $code)."
        }
        Restart-AfterCountdown 'no recovery request found on any fixed disk (no request, BitLocker locked, or the disk controller needs a driver this WinPE does not have).'
    }
    if ($hostRoots.Count -gt 1) {
        foreach ($r in $hostRoots) { Write-LoaderLog $r ("several volumes carry a pending-op.json ({0}); refused, nothing was changed" -f ($hostRoots -join ', ')) }
        Restart-AfterCountdown ("several volumes carry a recovery request ({0}); it cannot be told which one is meant. Nothing was changed." -f ($hostRoots -join ', '))
    }
    $hostRoot = $hostRoots[0]

    try {
        $pending = Get-Content -LiteralPath (Join-Path $hostRoot 'DMSRecovery\pending-op.json') -Raw -Encoding UTF8 | ConvertFrom-Json
    } catch {
        Restart-AfterCountdown "the recovery request cannot be read: $($_.Exception.Message)"
    }

    $recorded = ([string] $pending.host_volume_serial).Trim().ToLowerInvariant()
    if ($recorded) {
        $actualSerial = Get-VolumeSerial $hostRoot
        if ($actualSerial -ne $recorded) {
            $why = "volume $($hostRoot.Substring(0, 2)) has serial number '$actualSerial' but the request was written on volume '$recorded'"
            Write-LoaderLog $hostRoot "refused: $why"
            Restart-AfterCountdown "the request does not belong to this volume ($why). Nothing was changed."
        }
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
    $code = $LASTEXITCODE
    # 0 = finished (or the emergency shell), 42 = the runner deliberately stays at the prompt; anything else is a crash.
    if ($code -eq 0 -or $code -eq 42) { exit $code }
    Restart-AfterCountdown "the recovery runner ended unexpectedly (exit $code)."
} catch {
    Restart-AfterCountdown "the loader failed: $($_.Exception.Message)"
}
