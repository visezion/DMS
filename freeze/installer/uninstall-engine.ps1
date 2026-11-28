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
    }
    if ($null -ne $Report.maintenance) {
        $reasons.Add('a maintenance window is running; end it first')
    }
    if ($Report.restart_required) {
        $reasons.Add('a restart is still required to apply a pending protection change')
    }
    return @{ Safe = ($reasons.Count -eq 0); Reasons = $reasons.ToArray() }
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
