<#
.SYNOPSIS
    Removes the DMS Freeze engine (the Windows service "DmsFreeze") from this computer, but only when that is safe.

.DESCRIPTION
    Run from an elevated PowerShell prompt.

    The engine is the only thing that can thaw a protected computer in an orderly way, and removing it does NOT turn the write filter
    off. So this script first asks the engine for its protection state and REFUSES to continue while protection is active in the
    current session or configured for the next one (or while a maintenance window is running, or when the state cannot be read).

    The authorised way out of a protected state is one of the engine's own recovery paths:
      * the DMS server thaws the computer (an operator-approved job; the server also approves an engine uninstall), or
      * an offline recovery code:  dmsfreeze recovery challenge emergency_recovery
                                   dmsfreeze recovery redeem <challenge> <response from the DMS administrator> --restart now
    After the restart the computer is unprotected in both sessions and this script goes through.

    There is deliberately no switch that skips the check against a working engine. The one exception is an engine that cannot be reached
    at all (damaged installation): -EngineUnreachableOverride then lets an administrator remove it knowingly. That choice is logged.

    Removing the engine leaves the data directory (C:\ProgramData\DMS\Freeze: engine identity, recovery key, local password, events,
    logs) in place so that a later install continues with the same identity; -RemoveData deletes it too. Windows settings that enabling
    the Unified Write Filter changed (paging file, System Restore, SysMain, indexing, fast startup, defragmentation) are NOT restored.

.PARAMETER InstallDirectory
    The program folder. Default: C:\Program Files\DMS Freeze.

.PARAMETER RemoveData
    Also delete C:\ProgramData\DMS\Freeze (the recovery key stored on the DMS server stops being useful).

.PARAMETER EngineUnreachableOverride
    Only for an engine that cannot be started or reached at all: remove it without being able to read its protection state.

.PARAMETER KeepDriver
    Leave the native kernel driver (DmsFreezeFlt) installed. Without this switch, and only when no volume is configured for protection
    and the driver is not loaded, the script removes the DmsFreezeFlt entry it added to volume devices' UpperFilters (nothing else) and
    deletes the driver package with pnputil. It refuses (exit code 4) while any volume is configured for the native provider.

.PARAMETER StopTimeoutSeconds
    How long to wait for the service to stop. Default 60.

.NOTES
    Exit codes: 0 removed (or nothing to remove), 1 failed, 4 refused because protection is (or may be) active, 5 not elevated.
    Use -WhatIf to see what would be done without doing it (the protection check still runs: it only reads).
#>
[CmdletBinding(SupportsShouldProcess = $true)]
param(
    [string] $InstallDirectory = (Join-Path $env:ProgramFiles 'DMS Freeze'),
    [switch] $RemoveData,
    [switch] $EngineUnreachableOverride,
    [switch] $KeepDriver,
    [ValidateRange(10, 600)]
    [int] $StopTimeoutSeconds = 60
)

Set-StrictMode -Version 2.0
$ErrorActionPreference = 'Stop'

$ServiceName = 'DmsFreeze'
$EventSource = 'DMS Freeze'
$DataDirectory = Join-Path $env:ProgramData 'DMS\Freeze'

$ExitFailed = 1
$ExitRefused = 4
$ExitNotElevated = 5

function Write-Step([string] $Message) {
    Write-Host ("[uninstall] " + $Message)
}

function Stop-Uninstall([int] $Code, [string] $Message) {
    Write-Error $Message -ErrorAction Continue
    exit $Code
}

function Test-Elevated {
    $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
    $principal = New-Object Security.Principal.WindowsPrincipal($identity)
    return ($identity.IsSystem -or $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator))
}

function Wait-ServiceState([string] $Name, [string] $State, [int] $TimeoutSeconds) {
    $deadline = (Get-Date).AddSeconds($TimeoutSeconds)
    while ((Get-Date) -lt $deadline) {
        $service = Get-Service -Name $Name -ErrorAction SilentlyContinue
        if ($null -eq $service) { return ($State -eq 'Removed') }
        if ($service.Status.ToString() -eq $State) { return $true }
        Start-Sleep -Milliseconds 500
    }
    return $false
}

function Get-EngineStatus([string] $ConsolePath) {
    # Returns the protection report (parsed JSON) or $null when the engine cannot be reached.
    $ErrorActionPreference = 'Continue'
    if (-not (Test-Path -LiteralPath $ConsolePath -PathType Leaf)) { return $null }
    $text = & $ConsolePath status --json 2>$null
    if ($LASTEXITCODE -ne 0 -or -not $text) { return $null }
    try { return (($text -join "`n") | ConvertFrom-Json) } catch { return $null }
}

function Get-ProtectionVerdict($Report) {
    # Returns @{ Safe = <bool>; Reasons = <string[]> }. Anything that is not clearly "unprotected" is not safe.
    $reasons = New-Object System.Collections.Generic.List[string]
    $state = [string] $Report.effective_state
    if ($state -notin @('unprotected', 'unsupported')) {
        $reasons.Add("the engine reports the protection state '$state' for the current session")
    }
    foreach ($volume in @($Report.volumes)) {
        if ($volume.protected_current -ne $false) { $reasons.Add("volume $($volume.volume) is protected (or not known to be unprotected) in the current session") }
        if ($volume.protected_next -ne $false) { $reasons.Add("volume $($volume.volume) is protected (or not known to be unprotected) for the next session") }
        # A volume the native driver runs from a layout: its mode is in the control block (current session and next boot).
        if ($volume.session_mode -eq 'frozen') { $reasons.Add("volume $($volume.volume) is frozen in the current session (control block)") }
        if ($volume.next_mode -eq 'frozen') { $reasons.Add("volume $($volume.volume) is set to be frozen at the next boot (control block)") }
    }
    if ($null -ne $Report.maintenance) {
        $reasons.Add('a maintenance window is running; end it first')
    }
    if ($Report.restart_required) {
        $reasons.Add('a restart is still required to apply a pending protection change')
    }
    return @{ Safe = ($reasons.Count -eq 0); Reasons = $reasons.ToArray() }
}

$DriverServiceName = 'DmsFreezeFlt'
$DriverServiceKey = "HKLM:\SYSTEM\CurrentControlSet\Services\$DriverServiceName"
$DriverVolumesKey = "$DriverServiceKey\Parameters\Volumes"
$DriverLayoutKey = "$DriverServiceKey\Parameters\Layout"
$AgentServiceKey = 'HKLM:\SYSTEM\CurrentControlSet\Services\DMSAgent'

function Remove-AgentDependency {
    # The native system volume protection made the agent service depend on this engine (the state it writes lives in the engine's state space).
    # Once the engine service is gone that dependency would keep the agent from starting.
    if (-not (Test-Path -LiteralPath $AgentServiceKey)) { return }
    $current = @((Get-ItemProperty -LiteralPath $AgentServiceKey -Name 'DependOnService' -ErrorAction SilentlyContinue).DependOnService)
    if ($current -notcontains $ServiceName) { return }
    $kept = @($current | Where-Object { $_ -ne $ServiceName })
    if ($kept.Count -gt 0) { Set-ItemProperty -LiteralPath $AgentServiceKey -Name 'DependOnService' -Value $kept -Type MultiString }
    else { Remove-ItemProperty -LiteralPath $AgentServiceKey -Name 'DependOnService' }
    Write-Step "Removed '$ServiceName' from the DMSAgent service dependencies."
}

function Get-LayoutVolumes {
    # Volumes the native driver runs from a persistent layout (system volume protection, disk overlay, persistent spaces).
    if (-not (Test-Path -LiteralPath $DriverLayoutKey)) { return @() }
    return @((Get-Item -LiteralPath $DriverLayoutKey).GetValueNames() | Where-Object { $_ -ne '' })
}

function Get-ConfiguredDriverVolumes {
    # The volumes the native driver is configured to protect at the next start (one REG_DWORD per volume device instance id).
    if (-not (Test-Path -LiteralPath $DriverVolumesKey)) { return @() }
    $item = Get-Item -LiteralPath $DriverVolumesKey
    return @($item.GetValueNames() | Where-Object { $_ -ne '' })
}

function Get-DeviceUpperFilters([string] $InstanceId) {
    $property = Get-PnpDeviceProperty -InstanceId $InstanceId -KeyName 'DEVPKEY_Device_UpperFilters' -ErrorAction SilentlyContinue
    if ($null -eq $property -or $null -eq $property.PSObject.Properties['Data'] -or $null -eq $property.Data) { return @() }
    return @($property.Data)
}

function Remove-DriverFilterFromDevice([string] $InstanceId, [string[]] $Filters) {
    # Writes the list WITHOUT our entry on this one device (CM_DRP_UPPERFILTERS = 0x12, REG_MULTI_SZ; empty removes the value).
    if (-not ('DmsFreezeUninstall.Cm' -as [type])) {
        Add-Type -Namespace DmsFreezeUninstall -Name Cm -MemberDefinition @'
[DllImport("cfgmgr32.dll", CharSet = CharSet.Unicode)]
public static extern uint CM_Locate_DevNodeW(out uint devInst, string deviceId, uint flags);
[DllImport("cfgmgr32.dll", CharSet = CharSet.Unicode)]
public static extern uint CM_Set_DevNode_Registry_PropertyW(uint devInst, uint property, byte[] buffer, uint length, uint flags);
'@
    }
    $devInst = [uint32] 0
    if ([DmsFreezeUninstall.Cm]::CM_Locate_DevNodeW([ref] $devInst, $InstanceId, 0) -ne 0) { throw "CM_Locate_DevNode failed for $InstanceId." }
    $text = if ($Filters.Count -gt 0) { ($Filters -join "`0") + "`0`0" } else { '' }
    $bytes = [Text.Encoding]::Unicode.GetBytes($text)
    $buffer = if ($bytes.Length -gt 0) { $bytes } else { $null }
    if ([DmsFreezeUninstall.Cm]::CM_Set_DevNode_Registry_PropertyW($devInst, 0x12, $buffer, [uint32] $bytes.Length, 0) -ne 0) {
        throw "CM_Set_DevNode_Registry_Property(UpperFilters) failed for $InstanceId."
    }
}

function Remove-NativeDriver {
    [CmdletBinding(SupportsShouldProcess = $true)]
    param()
    # Kernel side cleanup. Reached only after the protection check passed. It never touches a driver that is configured for protection.
    $layouts = Get-LayoutVolumes
    if ($layouts.Count -gt 0) {
        # Not frozen (current or next: the verdict above checked the control blocks), but the persistent areas stay on disk: the driver in this
        # session may still write to those clusters directly, so nothing is deleted here. See KNOWN_LIMITATIONS.md for removing them by hand.
        Write-Warning ("The native driver has a persistent layout for $($layouts.Count) volume(s). They are thawed, so the driver is removed, " +
            "but the hidden DMSFreeze folders (control.bin, overlay.bin, state.vhdx, spaces) remain on those volumes. Remove them after the next restart " +
            "(and detach the state space first: it holds the engine and agent state).")
    }
    $configured = Get-ConfiguredDriverVolumes
    if ($configured.Count -gt 0) {
        Stop-Uninstall $ExitRefused ("The native driver is still configured to protect $($configured.Count) volume(s) for the next session " +
            "($($configured -join ', ')). Thaw the computer through the DMS server or an offline recovery code first; then run this script again.")
    }

    # ORDER MATTERS: our UpperFilters entry comes off EVERY volume device BEFORE the package or the service is removed. A thaw leaves the
    # entries in place (pass-through), and an entry that names a service that no longer exists keeps that volume from starting at the next
    # boot (problem code 32). This runs even when the service or package is already gone (a dangling entry). Only our own entry is removed,
    # per device, every other filter preserved. If it cannot be done and verified, nothing else is removed.
    $devices = @(Get-PnpDevice -Class Volume -ErrorAction SilentlyContinue)
    if ($devices.Count -eq 0) {
        Stop-Uninstall $ExitRefused 'The volume devices could not be listed, so the driver filter entries cannot be checked. Nothing was removed; run this script again from an elevated prompt.'
    }
    foreach ($device in $devices) {
        $filters = Get-DeviceUpperFilters $device.InstanceId
        if ($filters -contains $DriverServiceName) {
            $kept = @($filters | Where-Object { $_ -ne $DriverServiceName })
            if ($PSCmdlet.ShouldProcess($device.InstanceId, "Remove $DriverServiceName from the device's UpperFilters")) {
                try {
                    Remove-DriverFilterFromDevice $device.InstanceId $kept
                    if ((Get-DeviceUpperFilters $device.InstanceId) -contains $DriverServiceName) { throw 'the entry is still present after removal' }
                } catch {
                    Stop-Uninstall $ExitRefused ("Could not remove $DriverServiceName from the UpperFilters of $($device.InstanceId): $($_.Exception.Message). " +
                        'Nothing else was removed (deleting the driver while a volume still names it would keep that volume from starting).')
                }
                Write-Step "Removed $DriverServiceName from the UpperFilters of $($device.InstanceId)."
            }
        }
    }

    if (-not (Test-Path -LiteralPath $DriverServiceKey)) { return }

    if ((Get-Service -Name $DriverServiceName -ErrorAction SilentlyContinue).Status -eq 'Running') {
        Write-Warning ("The driver '$DriverServiceName' is loaded in this session, so it is left installed (it cannot be unloaded while a volume is filtered). " +
            "The filter entries were removed from the volume devices. Restart the computer and run this script again to remove the driver; the engine itself is removed now.")
        return
    }

    # Remove the driver package from the driver store (this deletes the DmsFreezeFlt service as well).
    $ErrorActionPreference = 'Continue'
    $listing = (& pnputil.exe /enum-drivers 2>&1) -join "`n"
    $ErrorActionPreference = 'Stop'
    $published = @()
    foreach ($block in ($listing -split "(?:\r?\n){2,}")) {
        if ($block -match 'Original Name:\s+DmsFreezeFlt\.inf' -and $block -match 'Published Name:\s+(oem\d+\.inf)') { $published += $Matches[1] }
    }
    foreach ($name in $published) {
        if ($PSCmdlet.ShouldProcess($name, 'Delete the DmsFreezeFlt driver package from the driver store')) {
            $ErrorActionPreference = 'Continue'
            $output = & pnputil.exe /delete-driver $name /uninstall 2>&1
            $code = $LASTEXITCODE
            $ErrorActionPreference = 'Stop'
            if ($code -ne 0 -and $code -ne 3010) { Write-Warning "pnputil could not delete $name (exit code $code): $($output -join ' ')" }
            else { Write-Step "Deleted the driver package $name." }
        }
    }
}

# ----- 1. checks -----------------------------------------------------------------------------------------------------

if (-not (Test-Elevated)) {
    Stop-Uninstall $ExitNotElevated 'This script must run from an elevated prompt (Run as administrator).'
}

$InstallDirectory = [IO.Path]::GetFullPath($InstallDirectory)
$consolePath = Join-Path $InstallDirectory 'dmsfreeze.exe'
$service = Get-Service -Name $ServiceName -ErrorAction SilentlyContinue

if ($null -eq $service -and -not (Test-Path -LiteralPath $InstallDirectory)) {
    Write-Step "Nothing to remove: the service '$ServiceName' and '$InstallDirectory' do not exist."
    exit 0
}

# ----- 2. is it safe? ---------------------------------------------------------------------------------------------------

if ($null -ne $service) {
    $startedForTheCheck = $false
    if ($service.Status -ne 'Running') {
        Write-Step 'The service is not running; starting it so that its protection state can be read.'
        try {
            Start-Service -Name $ServiceName
            Wait-ServiceState $ServiceName 'Running' 60 | Out-Null
            $startedForTheCheck = $true
        } catch {
            Write-Warning "The service could not be started: $($_.Exception.Message)"
        }
    }

    $report = $null
    $deadline = (Get-Date).AddSeconds(45)
    while ($null -eq $report -and (Get-Date) -lt $deadline) {
        $report = Get-EngineStatus $consolePath
        if ($null -eq $report) { Start-Sleep -Seconds 3 }
    }

    if ($null -eq $report) {
        if (-not $EngineUnreachableOverride) {
            Stop-Uninstall $ExitRefused ("The engine cannot be reached, so it cannot be confirmed that the computer is unprotected. " +
                "Fix or start the service and run this script again. If the installation is damaged beyond repair and you accept the " +
                "risk of leaving a protected computer without its engine, run it with -EngineUnreachableOverride.")
        }
        Write-Warning 'The engine cannot be reached. Continuing because -EngineUnreachableOverride was given; this choice is recorded in the Windows event log.'
        try {
            if ([System.Diagnostics.EventLog]::SourceExists($EventSource)) {
                Write-EventLog -LogName Application -Source $EventSource -EventId 9001 -EntryType Warning `
                    -Message ("DMS Freeze engine uninstall continued without reading the protection state (-EngineUnreachableOverride) by " + [Environment]::UserName + '.')
            }
        } catch { }
    }
    else {
        $verdict = Get-ProtectionVerdict $report
        if (-not $verdict.Safe) {
            $lines = @('Refusing to remove the DMS Freeze engine while the computer is (or may be) protected:')
            foreach ($reason in $verdict.Reasons) { $lines += "  - $reason" }
            $lines += ''
            $lines += 'Thaw the computer through an authorised path first, restart it, and run this script again:'
            $lines += '  * the DMS server: an operator-approved thaw (and engine uninstall) job, or'
            $lines += '  * offline recovery: dmsfreeze recovery challenge emergency_recovery, then'
            $lines += '    dmsfreeze recovery redeem <challenge> <response> --restart now'
            if ($startedForTheCheck) { $lines += "(The service was started only to read its state and is left running.)" }
            Stop-Uninstall $ExitRefused ($lines -join [Environment]::NewLine)
        }
        Write-Step 'The engine confirms the computer is unprotected in the current and the next session.'
    }
}

# ----- 2b. kernel driver (only when nothing is configured for protection) -------------------------------------------------

if (-not $KeepDriver) {
    # Even with -EngineUnreachableOverride a driver that is configured to protect volumes is never removed.
    Remove-NativeDriver -WhatIf:$WhatIfPreference
}

# ----- 3. remove ------------------------------------------------------------------------------------------------------------

try {
    if ($null -ne $service) {
        if ($PSCmdlet.ShouldProcess($ServiceName, 'Stop and delete the Windows service')) {
            if ((Get-Service -Name $ServiceName).Status -ne 'Stopped') {
                Stop-Service -Name $ServiceName -Force
                if (-not (Wait-ServiceState $ServiceName 'Stopped' $StopTimeoutSeconds)) { throw "The service '$ServiceName' did not stop within $StopTimeoutSeconds seconds." }
            }
            $ErrorActionPreference = 'Continue'
            $deleted = & sc.exe delete $ServiceName 2>&1
            $deleteCode = $LASTEXITCODE
            $ErrorActionPreference = 'Stop'
            if ($deleteCode -ne 0) { throw ("sc.exe delete failed with exit code $deleteCode`: " + ($deleted -join ' ')) }
            Wait-ServiceState $ServiceName 'Removed' 30 | Out-Null
            Write-Step "Removed the service '$ServiceName'."
            Remove-AgentDependency
        }
    }

    if ((Test-Path -LiteralPath $InstallDirectory) -and $PSCmdlet.ShouldProcess($InstallDirectory, 'Delete the program files')) {
        $removed = $false
        for ($attempt = 1; $attempt -le 5 -and -not $removed; $attempt++) {
            try {
                Remove-Item -LiteralPath $InstallDirectory -Recurse -Force
                $removed = $true
            } catch {
                if ($attempt -eq 5) { throw }
                Start-Sleep -Seconds 2   # a file may still be held for a moment after the service stopped
            }
        }
        Write-Step "Deleted '$InstallDirectory'."
    }

    $machinePath = [Environment]::GetEnvironmentVariable('Path', 'Machine')
    if ($machinePath) {
        $parts = @($machinePath -split ';' | Where-Object { $_ -ne '' })
        if (($parts -contains $InstallDirectory) -and $PSCmdlet.ShouldProcess('Machine PATH', "Remove '$InstallDirectory'")) {
            [Environment]::SetEnvironmentVariable('Path', (($parts | Where-Object { $_ -ne $InstallDirectory }) -join ';'), 'Machine')
            Write-Step 'Removed the install directory from the machine PATH.'
        }
    }

    if ([System.Diagnostics.EventLog]::SourceExists($EventSource) -and $PSCmdlet.ShouldProcess($EventSource, 'Unregister the Windows Event Log source')) {
        [System.Diagnostics.EventLog]::DeleteEventSource($EventSource)
        Write-Step "Unregistered the event log source '$EventSource'."
    }

    if ($RemoveData) {
        if ((Test-Path -LiteralPath $DataDirectory) -and $PSCmdlet.ShouldProcess($DataDirectory, 'Delete the engine data (identity, recovery key, local password, events, logs)')) {
            # With native system volume protection the state directories are junctions into the state space. Remove the junction itself, never what it
            # points to (Windows PowerShell 5.1 can follow a junction while deleting recursively): the state space is not part of the engine data.
            foreach ($child in @(Get-ChildItem -LiteralPath $DataDirectory -Force -ErrorAction SilentlyContinue | Where-Object { $_.Attributes -band [IO.FileAttributes]::ReparsePoint })) {
                [IO.Directory]::Delete($child.FullName)
                Write-Step "Removed the junction '$($child.FullName)' (its target was left alone)."
            }
            Remove-Item -LiteralPath $DataDirectory -Recurse -Force
            Write-Step "Deleted '$DataDirectory'."
        }
    }
    else {
        Write-Step "Kept the data directory '$DataDirectory' (engine identity, recovery key, local password, logs). Use -RemoveData to delete it."
    }

    Write-Step 'The Unified Write Filter itself and the Windows settings it changed when it was first enabled are left as they are.'
    Write-Step 'Done.'
    exit 0
}
catch {
    Write-Error "Uninstall failed: $($_.Exception.Message)" -ErrorAction Continue
    exit $ExitFailed
}
