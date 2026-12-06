<#
.SYNOPSIS
    Turns Driver Verifier on for DmsFreezeFlt.sys ONLY, in a disposable test VM (takes effect after a restart).

.DESCRIPTION
    Flags 0x209BB = the "standard" set: special pool (0x1), force IRQL checking (0x2), pool tracking (0x8), I/O verification (0x10),
    deadlock detection (0x20), DMA checking (0x80), security checks (0x100), miscellaneous checks (0x800) and DDI compliance checking
    (0x20000), as `verifier /standard` selects them. -LowResources adds low resources simulation (0x4): the driver must then fail
    requests with STATUS_INSUFFICIENT_RESOURCES and nothing else; use it only on a volume that is not the system volume.

    If the VM bug-checks at boot with DRIVER_VERIFIER_DETECTED_VIOLATION on a volume that holds the system: boot Safe Mode (the filter
    never attaches there) and run Disable-Verifier.ps1, or restore the snapshot. Same guards as every lab script.

.EXAMPLE
    $env:DMS_FREEZE_VM_TESTS = '1'; .\Enable-Verifier.ps1
#>
[CmdletBinding()]
param(
    [switch] $LowResources
)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'DmsFreezeFltTestVm.ps1')
Assert-DmsfzTestVm

$flags = 0x209BB
if ($LowResources) {
    $flags = $flags -bor 0x4
}
$hex = '0x{0:X}' -f $flags
& verifier.exe /flags $hex /driver DmsFreezeFlt.sys
if ($LASTEXITCODE -ne 0 -and $LASTEXITCODE -ne 2) {
    throw "verifier.exe failed with $LASTEXITCODE (a reboot-required result is normal)."
}
Write-Host "Driver Verifier flags $hex are set for DmsFreezeFlt.sys. Restart the VM, then check with: verifier /querysettings"
Write-Host 'Run the Test-Protocol3.ps1 stages again (Status first); the Verifier statistics are in: verifier /query'
