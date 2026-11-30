<#
.SYNOPSIS
    Phase 4 exit criterion 1 in a test VM: the filter attaches to the test volume, passes every request through unchanged, and
    detaches cleanly.

.DESCRIPTION
    With the filter installed by Install-TestFilter.ps1:
    1. Reads the driver's status (must be reachable, protocol 1, pass-through only, at least one attached volume) and the device stack.
    2. Writes files of several sizes, including sizes that are not a multiple of the sector or cluster size, flushes them, reads them
       back and compares SHA-256 hashes. The driver's read and write counters must have grown.
    3. Restarts the volume device -RestartCycles times (each restart is a remove and a fresh attach) and checks after every cycle
       that the files are unchanged and the filter is attached again.
    Writes a JSON report next to the files and returns a non-zero exit code on any failure. The test files stay on the volume,
    because in this phase writes reach the volume: nothing is redirected.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory)] [string] $Volume,
    [int] $RestartCycles = 3
)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'DmsFreezeFltTestVm.ps1')

Assert-DmsfzTestVm
$device = Get-DmsfzVolumeDevice $Volume
Assert-DmsfzSecondaryVolume $device.Letter

$failures = New-Object System.Collections.Generic.List[string]
function Check([bool] $condition, [string] $message) {
    if ($condition) {
        Write-Host "PASS  $message"
    } else {
        Write-Host "FAIL  $message" -ForegroundColor Red
        $failures.Add($message)
    }
}

$before = Get-DmsfzDriverStatus
Check $before.Reachable 'the control device answers'
if (-not $before.Reachable) {
    Write-Host $before.Error
    exit 1
}
Check ($before.ProtocolVersion -ge 1) "protocol version is reported (got $($before.ProtocolVersion))"
Check $before.PassThroughOnly 'the driver says it is pass-through only'
Check ($before.AttachedVolumes -ge 1) "at least one volume is attached (got $($before.AttachedVolumes))"
$stack = Get-DmsfzDeviceStack $device.InstanceId
Check (@($stack -match 'DmsFreezeFlt').Count -gt 0) "the device stack of $($device.Letter) holds the filter: $($stack -join ' > ')"

$dir = Join-Path "$($device.Letter)\" ('dmsfz-passthrough-' + (Get-Date -Format 'yyyyMMdd-HHmmss'))
New-Item -ItemType Directory -Force $dir | Out-Null
$random = New-Object System.Random 4207
$expected = @{}
foreach ($size in 1, 511, 512, 4095, 4096, 65537, 1048576, 8388608 + 123) {
    $bytes = New-Object byte[] $size
    $random.NextBytes($bytes)
    $path = Join-Path $dir "file-$size.bin"
    $stream = New-Object System.IO.FileStream($path, [IO.FileMode]::CreateNew, [IO.FileAccess]::Write, [IO.FileShare]::None, 4096, [IO.FileOptions]::WriteThrough)
    try {
        $stream.Write($bytes, 0, $bytes.Length)
        $stream.Flush($true)
    } finally {
        $stream.Dispose()
    }
    $expected[$path] = (Get-FileHash $path -Algorithm SHA256).Hash
}

function Test-Files([string] $when) {
    foreach ($path in $expected.Keys) {
        $actual = (Get-FileHash $path -Algorithm SHA256).Hash
        Check ($actual -eq $expected[$path]) "$when : $(Split-Path $path -Leaf) reads back unchanged"
    }
}

Test-Files 'after writing'
$after = Get-DmsfzDriverStatus
Check ($after.WritesPassed -gt $before.WritesPassed) "the write counter grew ($($before.WritesPassed) -> $($after.WritesPassed))"
Check ($after.ReadsPassed -ge $before.ReadsPassed) "the read counter did not go back ($($before.ReadsPassed) -> $($after.ReadsPassed))"

for ($cycle = 1; $cycle -le $RestartCycles; $cycle++) {
    $restarted = Restart-DmsfzDevice $device.InstanceId
    Check $restarted "restart cycle $cycle : the volume device restarted without a reboot"
    if (-not $restarted) {
        break
    }
    Start-Sleep -Seconds 2
    $status = Get-DmsfzDriverStatus
    Check ($status.Reachable -and $status.AttachedVolumes -ge 1) "restart cycle $cycle : the filter is attached again"
    Test-Files "restart cycle $cycle"
}

$report = [pscustomobject]@{
    Volume = $device.Letter
    InstanceId = $device.InstanceId
    DeviceStack = $stack
    StatusBefore = $before
    StatusAfter = Get-DmsfzDriverStatus
    RestartCycles = $RestartCycles
    Failures = $failures
    FinishedAt = (Get-Date).ToString('o')
    Windows = (Get-CimInstance Win32_OperatingSystem | Select-Object Caption, Version, BuildNumber)
}
$report | ConvertTo-Json -Depth 5 | Set-Content (Join-Path $dir 'report.json') -Encoding UTF8
Write-Host "Report: $(Join-Path $dir 'report.json')"

if ($failures.Count -gt 0) {
    Write-Host "$($failures.Count) check(s) failed." -ForegroundColor Red
    exit 1
}
Write-Host 'All checks passed.'
