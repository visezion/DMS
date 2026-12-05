<#
.SYNOPSIS
    Installs the DMS Freeze engine (the Windows service "DmsFreeze") on this computer.

.DESCRIPTION
    Run from an elevated PowerShell prompt, from the unpacked release (installer\ next to bin\).

      1. Checks that it is elevated and that the files in -SourceDirectory are the ones the release was built with (SHA256SUMS).
      2. Copies the engine to -InstallDirectory (default C:\Program Files\DMS Freeze) and restricts that folder: SYSTEM and
         Administrators full control, everybody else read and execute only (nobody but an administrator may replace the service binary).
      3. Creates the engine's data directory C:\ProgramData\DMS\Freeze with state, events, logs and secrets below it, readable and writable
         by SYSTEM and Administrators only. (The engine itself excludes these four folders from the write filter before it protects anything.)
      4. Registers the Windows Event Log source "DMS Freeze".
      5. Registers the service (LocalSystem, automatic start, depends on WMI) with failure recovery: restart after 5 s, 30 s and 60 s,
         counter reset after a day, and "non-crash failures count as failures" so an engine that exits with an error is restarted too.
      6. Starts the service and verifies the local API handshake (dmsfreeze.exe hello). If the engine does not answer, a fresh install is
         rolled back and an upgrade is restored from a backup copy.

    Installing does NOT freeze, thaw or otherwise change protection. The first protection change comes from the DMS server (policy)
    or from dmsfreeze.exe. Re-running with -Upgrade replaces the binaries and keeps the data directory (the engine's identity,
    recovery key, local password and state).

    Use -WhatIf to see what would be done without doing it.

.PARAMETER SourceDirectory
    Folder with Dms.Freeze.Service.exe, dmsfreeze.exe and their files. Default: the bin folder next to the installer folder (..\bin).

.PARAMETER InstallDirectory
    Where the program files go. Default: C:\Program Files\DMS Freeze.

.PARAMETER Upgrade
    Allow replacing an existing installation (the service is stopped, the files are replaced, the service is started again).

.PARAMETER AddToPath
    Also add the install directory to the machine PATH so that "dmsfreeze" works from any prompt.

.PARAMETER InstallDriver
    Also install the bundled native driver package now (pnputil /add-driver DmsFreezeFlt.inf /install). Off by default: the engine installs
    the driver itself when a configuration asks for the native provider. Installing the package attaches the filter to NO volume.
    The package is test-signed and loads only on a computer started with test signing.

.PARAMETER HandshakeTimeoutSeconds
    How long to wait for the engine to answer after starting it. Default 90.

.NOTES
    Exit codes: 0 installed, 1 failed, 2 wrong parameters or source, 3 the engine did not answer the handshake, 5 not elevated.
    The data directory path is fixed because the engine uses exactly that path.
#>
[CmdletBinding(SupportsShouldProcess = $true)]
param(
    [string] $SourceDirectory,
    [string] $InstallDirectory = (Join-Path $env:ProgramFiles 'DMS Freeze'),
    [switch] $Upgrade,
    [switch] $AddToPath,
    [switch] $InstallDriver,
    [ValidateRange(10, 600)]
    [int] $HandshakeTimeoutSeconds = 90
)

Set-StrictMode -Version 2.0
$ErrorActionPreference = 'Stop'

# (A $PSScriptRoot default inside param() is empty in Windows PowerShell 5.1, so the default is applied here.)
if ([string]::IsNullOrWhiteSpace($SourceDirectory)) { $SourceDirectory = Join-Path $PSScriptRoot '..\bin' }

$ServiceName = 'DmsFreeze'
$DisplayName = 'DMS Freeze Engine'
$ServiceDescription = 'Workstation protection engine (reboot to restore) managed by DMS. Do not stop it on a protected computer.'
$EventSource = 'DMS Freeze'
$DataDirectory = Join-Path $env:ProgramData 'DMS\Freeze'
$RequiredFiles = @('Dms.Freeze.Service.exe', 'dmsfreeze.exe')
$SupportedEditions = @('Enterprise', 'EnterpriseN', 'Education', 'EducationN', 'IoTEnterprise', 'IoTEnterpriseS', 'EnterpriseS', 'EnterpriseSN')

$ExitFailed = 1
$ExitUsage = 2
$ExitHandshake = 3
$ExitNotElevated = 5

function Write-Step([string] $Message) {
    Write-Host ("[install] " + $Message)
}

function Stop-Install([int] $Code, [string] $Message) {
    Write-Error $Message -ErrorAction Continue
    exit $Code
}

function Test-Elevated {
    $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
    $principal = New-Object Security.Principal.WindowsPrincipal($identity)
    return ($identity.IsSystem -or $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator))
}

function Test-SourceFiles([string] $Directory) {
    foreach ($name in $RequiredFiles) {
        if (-not (Test-Path -LiteralPath (Join-Path $Directory $name) -PathType Leaf)) {
            Stop-Install $ExitUsage "The source directory '$Directory' does not contain $name."
        }
    }

    # The release lists the SHA-256 of every file in SHA256SUMS (one level above bin\). When it is there, every listed file must match.
    $sums = Join-Path (Split-Path -Parent $Directory) 'SHA256SUMS'
    if (-not (Test-Path -LiteralPath $sums -PathType Leaf)) {
        Write-Warning 'No SHA256SUMS next to the source directory: the files could not be verified.'
        return
    }

    $root = Split-Path -Parent $Directory
    $checked = 0
    foreach ($line in Get-Content -LiteralPath $sums) {
        if ($line -notmatch '^([0-9a-fA-F]{64})\s+\*?(.+)$') { continue }
        $expected = $Matches[1].ToLowerInvariant()
        $relative = $Matches[2].Trim()
        $isProgramFile = $relative.StartsWith('bin/') -or $relative.StartsWith('bin\')
        $isDriverFile = $relative.StartsWith('driver/') -or $relative.StartsWith('driver\')
        if (-not $isProgramFile -and -not $isDriverFile) { continue }
        $path = Join-Path $root ($relative -replace '/', '\')
        if (-not (Test-Path -LiteralPath $path -PathType Leaf)) {
            Stop-Install $ExitUsage "SHA256SUMS lists '$relative' but the file is missing."
        }
        $actual = (Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLowerInvariant()
        if ($actual -ne $expected) {
            Stop-Install $ExitUsage "The file '$relative' does not match SHA256SUMS. The package is damaged or was modified; do not install it."
        }
        $checked++
    }
    Write-Step "Verified $checked files against SHA256SUMS."
}

function Set-RestrictedAcl([string] $Path, [switch] $UsersReadAndExecute) {
    # SIDs, not names, so this works on every Windows language: S-1-5-18 SYSTEM, S-1-5-32-544 Administrators, S-1-5-32-545 Users.
    $acl = New-Object System.Security.AccessControl.DirectorySecurity
    $acl.SetAccessRuleProtection($true, $false)
    $inherit = [System.Security.AccessControl.InheritanceFlags]'ContainerInherit, ObjectInherit'
    $propagation = [System.Security.AccessControl.PropagationFlags]::None
    foreach ($sid in @('S-1-5-18', 'S-1-5-32-544')) {
        $identity = New-Object System.Security.Principal.SecurityIdentifier($sid)
        $rule = New-Object System.Security.AccessControl.FileSystemAccessRule($identity, 'FullControl', $inherit, $propagation, 'Allow')
        $acl.AddAccessRule($rule)
    }
    if ($UsersReadAndExecute) {
        $users = New-Object System.Security.Principal.SecurityIdentifier('S-1-5-32-545')
        $acl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule($users, 'ReadAndExecute', $inherit, $propagation, 'Allow')))
    }
    Set-Acl -LiteralPath $Path -AclObject $acl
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

function Invoke-Sc([string[]] $Arguments) {
    $ErrorActionPreference = 'Continue'   # sc.exe reports problems through its exit code
    $output = & sc.exe @Arguments 2>&1
    if ($LASTEXITCODE -ne 0) {
        throw ("sc.exe " + ($Arguments -join ' ') + " failed with exit code $LASTEXITCODE`: " + ($output -join ' '))
    }
}

function Test-EngineHandshake([string] $ConsolePath, [int] $TimeoutSeconds) {
    $ErrorActionPreference = 'Continue'   # a console that fails while the engine starts is not an error here
    $deadline = (Get-Date).AddSeconds($TimeoutSeconds)
    while ((Get-Date) -lt $deadline) {
        $text = & $ConsolePath hello --json 2>$null
        if ($LASTEXITCODE -eq 0 -and $text) {
            try {
                $hello = ($text -join "`n") | ConvertFrom-Json
                if ($hello.name -eq 'dms-freeze-engine' -and $hello.api_version -eq 1) { return $hello }
            } catch {
                # Not JSON yet (the engine is still starting); try again.
            }
        }
        Start-Sleep -Seconds 2
    }
    return $null
}

function Add-MachinePath([string] $Directory) {
    $current = [Environment]::GetEnvironmentVariable('Path', 'Machine')
    $parts = @($current -split ';' | Where-Object { $_ -ne '' })
    if ($parts -notcontains $Directory) {
        [Environment]::SetEnvironmentVariable('Path', (($parts + $Directory) -join ';'), 'Machine')
        Write-Step "Added '$Directory' to the machine PATH (new prompts will see it)."
    }
}

# ----- 1. checks -----------------------------------------------------------------------------------------------------

if (-not (Test-Elevated)) {
    Stop-Install $ExitNotElevated 'This script must run from an elevated prompt (Run as administrator).'
}
if ([Environment]::OSVersion.Version.Major -lt 10) {
    Stop-Install $ExitUsage 'The DMS Freeze engine needs Windows 10 or later.'
}
if (-not [Environment]::Is64BitOperatingSystem) {
    Stop-Install $ExitUsage 'The DMS Freeze engine is a 64-bit program.'
}

$SourceDirectory = [IO.Path]::GetFullPath($SourceDirectory)
$InstallDirectory = [IO.Path]::GetFullPath($InstallDirectory)
Test-SourceFiles $SourceDirectory

$editionId = (Get-ItemProperty -Path 'HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion' -Name EditionID -ErrorAction SilentlyContinue).EditionID
if ($editionId -and ($SupportedEditions -notcontains $editionId)) {
    Write-Warning ("Windows edition '$editionId' does not include the Unified Write Filter (supported: " + ($SupportedEditions -join ', ') +
        '). The engine installs and reports "edition_unsupported"; it cannot freeze this computer.')
}

$existing = Get-Service -Name $ServiceName -ErrorAction SilentlyContinue
if ($null -ne $existing -and -not $Upgrade) {
    Stop-Install $ExitUsage "The service '$ServiceName' is already installed. Use -Upgrade to replace the program files and keep the engine's data."
}
$isUpgrade = ($null -ne $existing)

# ----- 2. transcript -------------------------------------------------------------------------------------------------

$stamp = (Get-Date).ToString('yyyyMMdd-HHmmss')
$transcriptStarted = $false
$backup = $null
$serviceCreated = $false

try {
    if ($PSCmdlet.ShouldProcess($DataDirectory, 'Create the data directories (state, events, logs, secrets) restricted to SYSTEM and Administrators')) {
        New-Item -ItemType Directory -Force -Path $DataDirectory | Out-Null
        Set-RestrictedAcl -Path $DataDirectory
        foreach ($sub in @('state', 'events', 'logs', 'secrets')) {
            New-Item -ItemType Directory -Force -Path (Join-Path $DataDirectory $sub) | Out-Null
        }
        try {
            Start-Transcript -Path (Join-Path $DataDirectory "logs\install-$stamp.log") | Out-Null
            $transcriptStarted = $true
        } catch {
            Write-Warning "Could not start the install transcript: $($_.Exception.Message)"
        }
    }

    Write-Step ("Installing DMS Freeze from '$SourceDirectory' to '$InstallDirectory'" + $(if ($isUpgrade) { ' (upgrade)' } else { '' }))

    # ----- 3. stop and back up an existing installation -----------------------------------------------------------------
    if ($isUpgrade) {
        if ($PSCmdlet.ShouldProcess($ServiceName, 'Stop the service for the upgrade')) {
            if ($existing.Status -ne 'Stopped') {
                Stop-Service -Name $ServiceName -Force
                if (-not (Wait-ServiceState $ServiceName 'Stopped' 60)) { throw "The service '$ServiceName' did not stop within 60 seconds." }
            }
        }
        if (Test-Path -LiteralPath $InstallDirectory) {
            $backup = "$InstallDirectory.previous-$stamp"
            if ($PSCmdlet.ShouldProcess($InstallDirectory, "Back up the current files to '$backup'")) {
                Copy-Item -LiteralPath $InstallDirectory -Destination $backup -Recurse -Force
            }
        }
    }

    # ----- 4. program files ---------------------------------------------------------------------------------------------
    if ($PSCmdlet.ShouldProcess($InstallDirectory, 'Copy the program files and restrict the folder')) {
        New-Item -ItemType Directory -Force -Path $InstallDirectory | Out-Null
        Copy-Item -Path (Join-Path $SourceDirectory '*') -Destination $InstallDirectory -Recurse -Force
        # The native driver package (when the release has one) is copied next to the engine, never installed here: the engine installs it
        # (pnputil) when a configuration asks for the native provider. -InstallDriver installs it now.
        $driverSource = Join-Path (Split-Path -Parent $SourceDirectory) 'driver'
        $driverTarget = Join-Path $InstallDirectory 'driver'
        if (Test-Path -LiteralPath $driverSource -PathType Container) {
            New-Item -ItemType Directory -Force -Path $driverTarget | Out-Null
            Copy-Item -Path (Join-Path $driverSource '*') -Destination $driverTarget -Recurse -Force
            Write-Step "Driver package copied to '$driverTarget' (not installed)."
        }
        Set-RestrictedAcl -Path $InstallDirectory -UsersReadAndExecute
        Write-Step 'Program files copied; the folder is writable by SYSTEM and Administrators only.'

        if ($InstallDriver) {
            $inf = Join-Path $driverTarget 'DmsFreezeFlt.inf'
            if (-not (Test-Path -LiteralPath $inf -PathType Leaf)) { throw "-InstallDriver was given but this release has no driver package ('$inf')." }
            $ErrorActionPreference = 'Continue'
            $pnputil = & pnputil.exe /add-driver $inf /install 2>&1
            $pnputilCode = $LASTEXITCODE
            $ErrorActionPreference = 'Stop'
            if ($pnputilCode -ne 0 -and $pnputilCode -ne 3010) {
                throw ("pnputil could not install the driver package (exit code $pnputilCode). The driver is test-signed and loads only with test signing on: " + ($pnputil -join ' '))
            }
            Write-Step 'Driver package installed (no volume is filtered until a native configuration is applied).'

            # The driver's control device exists only while a volume is filtered, so the engine cannot ask the driver what it can do before the first
            # volume is protected. It reads what the package says (driver.json) from here. Written only for the package that was just installed.
            $manifestPath = Join-Path $driverTarget 'driver.json'
            if (Test-Path -LiteralPath $manifestPath -PathType Leaf) {
                try {
                    $manifest = Get-Content -LiteralPath $manifestPath -Raw | ConvertFrom-Json
                    $flags = @{ ram_overlay = 0x2; disk_overlay = 0x4; system_volume = 0x8; pass_through_ranges = 0x10; control_block = 0x20; overlay_encryption = 0x40 }
                    $mask = 0
                    foreach ($name in @($manifest.capabilities)) { if ($flags.ContainsKey([string] $name)) { $mask = $mask -bor $flags[[string] $name] } }
                    $settings = 'HKLM:\SOFTWARE\DMS\Freeze\NativeProvider'
                    New-Item -Path $settings -Force | Out-Null
                    New-ItemProperty -Path $settings -Name 'DriverProtocol' -Value ([int] $manifest.protocol_version) -PropertyType DWord -Force | Out-Null
                    New-ItemProperty -Path $settings -Name 'DriverCapabilities' -Value ([int] $mask) -PropertyType DWord -Force | Out-Null
                    Write-Step ("Recorded the driver's protocol $($manifest.protocol_version) and capabilities ($(@($manifest.capabilities) -join ', ')).")
                } catch { Write-Warning "The driver capabilities could not be recorded from driver.json: $($_.Exception.Message)" }
            }
        }
    }

    # ----- 5. event log source ------------------------------------------------------------------------------------------
    if (-not [System.Diagnostics.EventLog]::SourceExists($EventSource)) {
        if ($PSCmdlet.ShouldProcess($EventSource, 'Register the Windows Event Log source')) {
            [System.Diagnostics.EventLog]::CreateEventSource($EventSource, 'Application')
            Write-Step "Registered the event log source '$EventSource'."
        }
    }

    # ----- 6. the service -------------------------------------------------------------------------------------------------
    $servicePath = Join-Path $InstallDirectory 'Dms.Freeze.Service.exe'
    if (-not $isUpgrade) {
        if ($PSCmdlet.ShouldProcess($ServiceName, 'Register the Windows service')) {
            New-Service -Name $ServiceName -BinaryPathName ('"' + $servicePath + '"') -DisplayName $DisplayName `
                -Description $ServiceDescription -StartupType Automatic -DependsOn 'Winmgmt' | Out-Null
            $serviceCreated = $true
            Write-Step "Registered the service '$ServiceName' (LocalSystem, automatic start)."
        }
    }

    if ($PSCmdlet.ShouldProcess($ServiceName, 'Configure failure recovery')) {
        # Restart after 5 s, 30 s and 60 s; the failure counter resets after one day; an exit with an error counts as a failure.
        Invoke-Sc @('failure', $ServiceName, 'reset=', '86400', 'actions=', 'restart/5000/restart/30000/restart/60000')
        Invoke-Sc @('failureflag', $ServiceName, '1')
        Write-Step 'Failure recovery configured (restart after 5 s, 30 s, 60 s).'
    }

    if ($AddToPath -and $PSCmdlet.ShouldProcess('Machine PATH', "Add '$InstallDirectory'")) {
        Add-MachinePath $InstallDirectory
    }

    # ----- 7. start and verify the handshake --------------------------------------------------------------------------------
    if ($PSCmdlet.ShouldProcess($ServiceName, 'Start the service and verify the local API handshake')) {
        Start-Service -Name $ServiceName
        if (-not (Wait-ServiceState $ServiceName 'Running' 60)) { throw "The service '$ServiceName' did not reach the Running state within 60 seconds." }

        $consolePath = Join-Path $InstallDirectory 'dmsfreeze.exe'
        $hello = Test-EngineHandshake $consolePath $HandshakeTimeoutSeconds
        if ($null -eq $hello) {
            if ($transcriptStarted) { Write-Warning "Check the engine log in '$DataDirectory\logs'." }
            throw "The engine started but did not answer the local API handshake within $HandshakeTimeoutSeconds seconds."
        }

        Write-Step ("Engine {0} answered (API {1}, install id {2})." -f $hello.version, $hello.api_version, $hello.install_id)
        if ($null -ne $backup -and (Test-Path -LiteralPath $backup)) {
            Remove-Item -LiteralPath $backup -Recurse -Force -ErrorAction SilentlyContinue
        }
    }

    Write-Step 'Done. Protection is unchanged: freeze or thaw from the DMS server or with dmsfreeze.exe (try: dmsfreeze status).'
    exit 0
}
catch {
    $failure = $_.Exception.Message
    Write-Error "Installation failed: $failure" -ErrorAction Continue
    $handshakeFailed = $failure -like '*handshake*'

    try {
        if ($serviceCreated) {
            # A fresh install that did not work leaves nothing behind (the data directory stays: it holds no state yet and the logs).
            Write-Step 'Rolling back the new service.'
            Stop-Service -Name $ServiceName -Force -ErrorAction SilentlyContinue
            Wait-ServiceState $ServiceName 'Stopped' 30 | Out-Null
            & sc.exe delete $ServiceName | Out-Null
            Remove-Item -LiteralPath $InstallDirectory -Recurse -Force -ErrorAction SilentlyContinue
        }
        elseif ($isUpgrade -and $null -ne $backup -and (Test-Path -LiteralPath $backup)) {
            Write-Step "Restoring the previous files from '$backup'."
            Stop-Service -Name $ServiceName -Force -ErrorAction SilentlyContinue
            Wait-ServiceState $ServiceName 'Stopped' 30 | Out-Null
            Copy-Item -Path (Join-Path $backup '*') -Destination $InstallDirectory -Recurse -Force
            Start-Service -Name $ServiceName -ErrorAction SilentlyContinue
        }
    } catch {
        Write-Warning "The rollback itself failed: $($_.Exception.Message)"
    }

    if ($handshakeFailed) { exit $ExitHandshake }
    exit $ExitFailed
}
finally {
    if ($transcriptStarted) {
        try { Stop-Transcript | Out-Null } catch { }
    }
}
