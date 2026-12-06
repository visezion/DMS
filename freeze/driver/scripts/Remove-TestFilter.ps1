<#
.SYNOPSIS
    Removes the Phase 4 test filter that Install-TestFilter.ps1 installed in this test VM.

.DESCRIPTION
    Takes DmsFreezeFlt out of the recorded volume's UpperFilters (any filter added by something else since is kept), restarts the
    volume so the filter detaches, removes the driver package from the driver store (pnputil /delete-driver /uninstall), and deletes
    the state file. It works whether or not the driver is running, and also in Safe Mode.
#>
[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'DmsFreezeFltTestVm.ps1')

Assert-DmsfzTestVm
$state = Read-DmsfzState
if (-not $state) {
    throw "No test installation is recorded in $script:DmsfzStateFile."
}

$current = Get-DmsfzUpperFilters $state.InstanceId
$remaining = @($current | Where-Object { $_ -ne $script:DmsfzServiceName })
Set-DmsfzUpperFilters $state.InstanceId $remaining
Write-Host "UpperFilters of $($state.InstanceId): $(if ($remaining.Count) { $remaining -join ', ' } else { '(none)' })"

# A protocol 2 or 3 configuration of this volume goes too (a volume that owns a control block refuses to stop: restart the VM then).
foreach ($subKey in 'Layout', 'Volumes') {
    Remove-ItemProperty -Path "HKLM:\SYSTEM\CurrentControlSet\Services\DmsFreezeFlt\Parameters\$subKey" -Name $state.InstanceId -ErrorAction SilentlyContinue
}

$restarted = Restart-DmsfzDevice $state.InstanceId

$output = (& pnputil.exe /delete-driver $state.PublishedInf /uninstall) -join "`n"
Write-Host $output
if ($LASTEXITCODE -ne 0) {
    Write-Warning "pnputil could not remove $($state.PublishedInf) yet. After a restart of the VM run: pnputil /delete-driver $($state.PublishedInf) /uninstall"
}

Remove-Item $script:DmsfzStateFile -Force
if (-not $restarted) {
    Write-Host 'Restart the VM to finish detaching the filter.'
}
Write-Host 'Removed.'
