<#
.SYNOPSIS
    Turns Driver Verifier off in a disposable test VM (takes effect after a restart).

.DESCRIPTION
    Removes DmsFreezeFlt.sys from the verified drivers and resets the Verifier settings (`verifier /reset`), which also clears
    anything else that was enabled in this VM. Same guards as every lab script. Works in Safe Mode too.

.EXAMPLE
    $env:DMS_FREEZE_VM_TESTS = '1'; .\Disable-Verifier.ps1
#>
[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'DmsFreezeFltTestVm.ps1')
Assert-DmsfzTestVm

& verifier.exe /query | Out-Host
& verifier.exe /reset
if ($LASTEXITCODE -ne 0 -and $LASTEXITCODE -ne 2) {
    throw "verifier.exe /reset failed with $LASTEXITCODE."
}
Write-Host 'Driver Verifier is reset. Restart the VM for it to take effect.'
