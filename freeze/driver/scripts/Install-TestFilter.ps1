<#
.SYNOPSIS
    Installs the Phase 4 pass-through filter on ONE secondary volume of a disposable test VM.

.DESCRIPTION
    Development VM only (Secure Boot off, test signing on). Steps:
    1. Checks that this is a disposable test VM (DmsFreezeFltTestVm.ps1, Assert-DmsfzTestVm) and that the volume is not the
       system volume, holds no paging file and does not hold Windows.
    2. Optionally trusts the test certificate in this VM (-TestCertificate) and turns test signing on (-EnableTestSigning, then
       restart the VM and run the script again).
    3. Adds the driver package to the driver store (pnputil /add-driver /install), which creates the DmsFreezeFlt service.
    4. Appends DmsFreezeFlt to the UpperFilters of that volume's device only (never the class, never overwriting other filters)
       and records the previous list in C:\ProgramData\DmsFreezeFltTest\state.json for Remove-TestFilter.ps1.
    5. Restarts the volume device so the filter attaches, then prints the driver stack and the driver's status.

    Recovery if the VM misbehaves: restore the VM snapshot. Without a snapshot, boot Safe Mode (the filter never attaches there)
    and run Remove-TestFilter.ps1, or remove DmsFreezeFlt from the device's UpperFilters offline (freeze/driver/BUILD.md).

.EXAMPLE
    $env:DMS_FREEZE_VM_TESTS = '1'; .\Install-TestFilter.ps1 -PackagePath C:\dmsfz\package -Volume D: -TestCertificate C:\dmsfz\DmsFreezeTest.cer
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory)] [string] $PackagePath,
    [Parameter(Mandatory)] [string] $Volume,
    [string] $TestCertificate,
    [switch] $EnableTestSigning,
    [switch] $SkipInstall
)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'DmsFreezeFltTestVm.ps1')

Assert-DmsfzTestVm
$device = Get-DmsfzVolumeDevice $Volume
Assert-DmsfzSecondaryVolume $device.Letter

$testSigningOn = (& bcdedit.exe /enum '{current}') -match '^testsigning\s+Yes'
if (-not $testSigningOn) {
    if ($EnableTestSigning) {
        & bcdedit.exe /set testsigning on
        if ($LASTEXITCODE -ne 0) {
            throw 'bcdedit /set testsigning on failed. Secure Boot must be off in this development VM (test signing does not work with it on).'
        }
        Write-Host 'Test signing is now on. Restart the VM, then run this script again without -EnableTestSigning.'
        return
    }
    throw 'Test signing is off in this VM. Run again with -EnableTestSigning (development VM with Secure Boot off), then restart.'
}

if ($TestCertificate) {
    foreach ($store in 'Cert:\LocalMachine\Root', 'Cert:\LocalMachine\TrustedPublisher') {
        Import-Certificate -FilePath $TestCertificate -CertStoreLocation $store | Out-Null
    }
    Write-Host "Trusted the test certificate in this VM: $TestCertificate"
}

$state = Read-DmsfzState
if (-not $SkipInstall) {
    if ($state) {
        throw "A test installation is already recorded in $script:DmsfzStateFile. Run Remove-TestFilter.ps1 first."
    }

    $inf = Join-Path $PackagePath 'DmsFreezeFlt.inf'
    $output = (& pnputil.exe /add-driver "$inf" /install) -join "`n"
    Write-Host $output
    if ($LASTEXITCODE -ne 0 -or $output -notmatch 'Published Name:\s+(oem\d+\.inf)') {
        throw 'pnputil could not add the driver package.'
    }
    $publishedName = $Matches[1]

    $previous = Get-DmsfzUpperFilters $device.InstanceId
    if ($previous -contains $script:DmsfzServiceName) {
        throw "$($device.Letter) already lists $script:DmsfzServiceName as a filter."
    }

    $state = [pscustomobject]@{
        Volume = $device.Letter
        InstanceId = $device.InstanceId
        PreviousUpperFilters = @($previous)
        PublishedInf = $publishedName
        InstalledAt = (Get-Date).ToString('o')
    }
    Write-DmsfzState $state

    Set-DmsfzUpperFilters $device.InstanceId (@($previous) + $script:DmsfzServiceName)
    Write-Host "UpperFilters of $($device.InstanceId): $((Get-DmsfzUpperFilters $device.InstanceId) -join ', ')"

    if (-not (Restart-DmsfzDevice $device.InstanceId)) {
        return
    }
}

Write-Host "Driver stack of $($device.Letter), top first:"
Get-DmsfzDeviceStack $device.InstanceId | ForEach-Object { Write-Host "  $_" }
Get-DmsfzDriverStatus | Format-List | Out-String | Write-Host
