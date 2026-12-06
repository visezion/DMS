<#
  ============================================================================================================================================
  DMS RECOVERY RUNNER (WinPE side)                    *** PILOT. RUN IT ONLY ON MACHINES WHOSE CONTENTS MAY BE REPLACED. ***
  ============================================================================================================================================
  Started by dms-recovery-loader.ps1 inside the customer-built DMS WinPE, with -HostRoot <drive>:\ (the volume that holds \DMSRecovery).
  The engine wrote \DMSRecovery\pending-op.json; this runner executes it and writes \DMSRecovery\result.json, then restarts.

  Operations
    reimage   : verify the image hash, clear the volume (keeping \DMSRecovery and the keep paths), apply the WIM with DISM. For a generalized
                (golden) image, then personalize the applied Windows: offline drivers, the per-PC answer file (name, offline domain join, local
                admin), the first-boot bootstrap that re-installs the DMS agent, boot files (bcdboot) and the image marker in the registry.
    capture   : capture the volume (a sysprep-generalized reference PC) to \DMSRecovery\images\capture-<id>.wim, record its hash, then give the
                reference PC its own answer file back so it comes back named, joined and enrolled.
    boot_once : emergency shell; nothing is changed.

  Safety
    Nothing is deleted before (1) the request is read and has a nonce, (2) the image sits directly in \DMSRecovery\images and its SHA-256 equals
    the request's, (3) DISM can read the image index, (4) the volume is readable (BitLocker), (5) the personalization files exist.
    A failure before the purge leaves the volume untouched and restarts into Windows. A failure after it is retried once; if the apply still
    fails, or anything else goes wrong after the purge, the recovery entry becomes the default boot entry so the PC comes back here (at most 3
    attempts, then it stays at the prompt, exit code 42), and the image is still in \DMSRecovery\images. Any other crash restarts after a countdown.
    The request must be unambiguous: one volume with a pending-op.json, and (when the request records one) the volume serial number must match.
    Manual re-apply: dism /Apply-Image /ImageFile:<drive>:\DMSRecovery\images\<file> /Index:<n> /ApplyDir:<drive>:\
    Logs: \DMSRecovery\logs.
#>
param(
    [string] $HostRoot,
    # Bare metal: the root of a DMS USB imaging kit (\DMSKit\kit.json). The PC's internal disk is erased and imaged from the stick.
    [string] $KitRoot,
    # Tests dot-source the script with -NoMain to load the functions only.
    [switch] $NoMain
)

$ErrorActionPreference = 'Stop'
$script:RunnerVersion = '3'
# Exit code of a deliberate "stay at the command prompt" (the loader restarts after a countdown for any other failure).
$script:StayCode = 42
$script:PurgeStarted = $false
$script:State = $null
$script:Kit = $null
$script:Steps = New-Object System.Collections.Generic.List[object]
$script:Started = (Get-Date).ToUniversalTime().ToString('o')
$script:Pending = $null
$script:Attempt = 1
$script:LogDir = $null
$script:Extra = [ordered]@{}

# ---- plumbing ---------------------------------------------------------------------------------------------------------------------------------

# Every external program goes through here (tests replace it).
function Invoke-Tool([string] $FilePath, [string[]] $Arguments) {
    # Windows PowerShell 5.1 turns a native program's stderr into a terminating NativeCommandError under 'Stop' (reg load, mountvol, ...):
    # run it under 'Continue' and flatten the error records to their text.
    $ErrorActionPreference = 'Continue'
    $output = & $FilePath @Arguments 2>&1 | ForEach-Object { if ($_ -is [System.Management.Automation.ErrorRecord]) { $_.Exception.Message } else { $_ } } | Out-String
    $code = $LASTEXITCODE
    if ($script:LogDir) {
        try { Add-Content -LiteralPath (Join-Path $script:LogDir 'tools.log') -Value ("> {0} {1}`r`n{2}exit {3}`r`n" -f $FilePath, (Hide-Secrets $Arguments), (Hide-Secrets $output), $code) } catch { }
    }
    return [pscustomobject]@{ ExitCode = $code; Output = $output }
}

# Recovery passwords (48 digits in 8 groups) never reach tools.log: the value after -RecoveryPassword and anything shaped like a key.
function Hide-Secrets($value) {
    if ($value -is [string]) { return ($value -replace '\d{6}(-\d{6}){7}', '<recovery key hidden>') }
    $out = @()
    $hide = $false
    foreach ($a in @($value)) {
        if ($hide) { $out += '<hidden>'; $hide = $false; continue }
        if ([string] $a -match '^-(RecoveryPassword|rp)$') { $hide = $true }
        $out += (Hide-Secrets ([string] $a))
    }
    return ($out -join ' ')
}

function Add-Step([string] $name, [bool] $ok, [string] $detail) {
    $script:Steps.Add([ordered]@{ name = $name; ok = $ok; detail = $detail; at = (Get-Date).ToUniversalTime().ToString('o') }) | Out-Null
    Write-Host ("[{0}] {1}: {2}" -f $(if ($ok) { 'ok  ' } else { 'FAIL' }), $name, $detail)
}

function Write-Result([bool] $ok, [string] $message, $imageHashVerified) {
    if (-not $HostRoot) { return }
    $result = [ordered]@{
        op                  = if ($script:Pending) { $script:Pending.op } else { 'unknown' }
        nonce               = if ($script:Pending) { $script:Pending.nonce } else { '' }
        ok                  = $ok
        message             = $message
        started_at          = $script:Started
        finished_at         = (Get-Date).ToUniversalTime().ToString('o')
        baseline_id         = if ($script:Pending) { $script:Pending.baseline_id } else { $null }
        image_hash_verified = $imageHashVerified
        attempt             = $script:Attempt
        runner_version      = $script:RunnerVersion
        steps               = @($script:Steps)
    }
    foreach ($k in $script:Extra.Keys) { $result[$k] = $script:Extra[$k] }
    $json = $result | ConvertTo-Json -Depth 6
    [System.IO.File]::WriteAllText((Join-Path $HostRoot 'DMSRecovery\result.json'), $json, (New-Object System.Text.UTF8Encoding($false)))
}

function Restart-Pc([int] $seconds = 5) {
    try { Stop-Transcript | Out-Null } catch { }
    Start-Sleep -Seconds $seconds
    Invoke-Tool 'wpeutil.exe' @('reboot') | Out-Null
    exit 0
}

function Stop-Run([string] $message, [bool] $reboot) {
    Add-Step 'stop' $false $message
    # Writing the result must never keep the PC from restarting.
    try { Write-Result $false $message $null } catch { Write-Host "result.json could not be written: $($_.Exception.Message)" }
    if ($reboot) { Restart-Pc 10 }
    Write-Host 'Staying at the command prompt. Restart with: wpeutil reboot'
    exit $script:StayCode
}

function Get-RootPath([string] $relative) { return (Join-Path $HostRoot ('DMSRecovery\' + $relative.TrimStart('\'))) }

# The volume serial number (lower case hex, no 0x) from fsutil, or $null. The 0x value is parsed so the text language does not matter.
function Get-VolumeSerial([string] $drive) {
    $r = Invoke-Tool 'fsutil.exe' @('fsinfo', 'volumeinfo', $drive.Substring(0, 2))
    if ($r.ExitCode -eq 0 -and $r.Output -match '0x([0-9a-fA-F]{4,16})') { return $Matches[1].ToLowerInvariant() }
    return $null
}

# $null when the request may run on this volume, otherwise why not. A request without a recorded serial (older engine) is not checked.
function Test-HostIdentity([string] $drive, $pending) {
    $expected = ([string] $pending.host_volume_serial).Trim().ToLowerInvariant()
    if (-not $expected) { return $null }
    $actual = Get-VolumeSerial $drive
    if (-not $actual) { return "the serial number of volume $($drive.Substring(0, 2)) cannot be read, so it cannot be matched with the request ($expected)" }
    if ($actual -ne $expected) { return "volume $($drive.Substring(0, 2)) has serial number $actual but the request was written on volume $expected" }
    return $null
}

# Fixed volumes that carry a request (more than one means the right one cannot be told).
function Find-RequestVolumes {
    $found = @()
    foreach ($drive in [System.IO.DriveInfo]::GetDrives()) {
        if ($drive.DriveType -eq 'Fixed' -and $drive.IsReady -and (Test-Path -LiteralPath (Join-Path $drive.Name 'DMSRecovery\pending-op.json'))) { $found += $drive.Name }
    }
    return $found
}

# 'UEFI', 'Legacy' or $null (unknown). WinPE sets %firmware_type%; the registry value is the fallback (1 = BIOS, 2 = UEFI).
function Get-FirmwareType {
    if ($env:firmware_type) { return $env:firmware_type }
    $v = (Get-ItemProperty -LiteralPath 'HKLM:\SYSTEM\CurrentControlSet\Control' -Name PEFirmwareType -ErrorAction SilentlyContinue).PEFirmwareType
    if ($v -eq 2) { return 'UEFI' }
    if ($v -eq 1) { return 'Legacy' }
    return $null
}

# ---- boot configuration -------------------------------------------------------------------------------------------------------------------

function Get-BcdDefault {
    $r = Invoke-Tool 'bcdedit.exe' @('/enum', '{bootmgr}')
    if ($r.Output -match '(?m)^default\s+(\{[0-9a-fA-F-]+\}|\{\w+\})') { return $Matches[1] }
    return $null
}

# The OS loader entries whose device is a VHD file (DMS Native Protection boot entries); stale once Windows is applied to the volume itself.
function Get-VhdLoaderIds([string] $enumOutput) {
    $ids = @()
    foreach ($block in ($enumOutput -split "(\r?\n){2,}")) {
        if ($block -match '(?m)^identifier\s+(\{[0-9a-fA-F-]+\})' ) {
            $id = $Matches[1]
            if ($block -match '(?m)^(device|osdevice)\s+vhd=') { $ids += $id }
        }
    }
    return $ids
}

# ---- purge --------------------------------------------------------------------------------------------------------------------------------

# Top-level names that survive the purge: the recovery folder, the keep paths and what Windows itself owns at the root.
function Get-KeepNames {
    $names = @('DMSRecovery', 'System Volume Information', '$RECYCLE.BIN', 'pagefile.sys', 'hiberfil.sys', 'swapfile.sys')
    foreach ($k in @($script:Pending.keep_paths)) { if ($k -and $names -notcontains $k) { $names += [string] $k } }
    return $names
}

# Removes a file or folder tree. Reparse points (junctions, symbolic links) at any depth are deleted as links and never entered:
# Remove-Item -Recurse can follow a nested junction in Windows PowerShell 5.1 and delete what it points to.
function Remove-TreeNoFollow([string] $path) {
    $item = Get-Item -LiteralPath $path -Force
    if ($item.Attributes -band [System.IO.FileAttributes]::ReparsePoint) {
        if ($item.PSIsContainer) { [System.IO.Directory]::Delete($path, $false) } else { [System.IO.File]::Delete($path) }
    } elseif ($item.PSIsContainer) {
        foreach ($child in [System.IO.Directory]::GetFileSystemEntries($path)) { Remove-TreeNoFollow $child }
        [System.IO.Directory]::Delete($path, $false)
    } else {
        [System.IO.File]::SetAttributes($path, [System.IO.FileAttributes]::Normal)
        [System.IO.File]::Delete($path)
    }
}

# Deletes everything at the volume root except the keep names. Junctions and symbolic links are removed as links, never followed
# (a junction such as "Documents and Settings" points back into the volume).
function Clear-Volume {
    $keep = Get-KeepNames
    $empty = Join-Path $env:TEMP 'dms-empty'
    New-Item -ItemType Directory -Force -Path $empty | Out-Null
    $xd = @(); $xf = @()
    foreach ($k in $keep) { $xd += (Join-Path $HostRoot $k); $xf += $k }
    $r = Invoke-Tool 'robocopy.exe' (@($empty, $HostRoot, '/MIR', '/B', '/XJ', '/R:0', '/W:0', '/NFL', '/NDL', '/NJH', '/NJS', '/XD') + $xd + @('/XF') + $xf)
    if ($r.ExitCode -ge 8) { return "robocopy exit $($r.ExitCode)" }

    # What robocopy left (links it skipped with /XJ, files it could not delete): remove links as links, the rest forcibly.
    foreach ($item in @(Get-ChildItem -LiteralPath $HostRoot -Force -ErrorAction SilentlyContinue)) {
        if ($keep -contains $item.Name) { continue }
        try {
            Remove-TreeNoFollow $item.FullName
        } catch {
            return "could not remove $($item.FullName): $($_.Exception.Message)"
        }
    }
    $left = @(Get-ChildItem -LiteralPath $HostRoot -Force -ErrorAction SilentlyContinue | Where-Object { $keep -notcontains $_.Name } | ForEach-Object { $_.Name })
    if ($left.Count -gt 0) { return 'still on the volume after the purge: ' + ($left -join ', ') }
    return $null
}

# ---- personalization ----------------------------------------------------------------------------------------------------------------------

function Add-Drivers([string] $windowsRoot) {
    $drivers = [string] $script:Pending.personalize.drivers
    if (-not $drivers) { Add-Step 'drivers' $true 'no driver pack for this model'; return }
    $dir = Get-RootPath $drivers
    if (-not (Test-Path -LiteralPath $dir)) { Add-Step 'drivers' $false "driver folder missing: $dir"; return }
    $r = Invoke-Tool 'dism.exe' @("/Image:$windowsRoot", '/Add-Driver', "/Driver:$dir", '/Recurse', "/LogPath:$(Join-Path $script:LogDir 'dism-drivers.log')")
    # A driver that does not install must not stop the PC from coming back: the step is recorded and the agent reports it.
    Add-Step 'drivers' ($r.ExitCode -eq 0) "dism /Add-Driver exit $($r.ExitCode)"
}

function Set-AnswerFile([string] $windowsRoot) {
    $panther = Join-Path $windowsRoot 'Windows\Panther'
    # Answer files that came with the image would win over ours (implicit search order): remove them.
    foreach ($p in @((Join-Path $panther 'Unattend'), (Join-Path $panther 'unattend.xml'), (Join-Path $panther 'autounattend.xml'), (Join-Path $windowsRoot 'Windows\System32\Sysprep\unattend.xml'), (Join-Path $windowsRoot 'Windows\System32\Sysprep\Panther\unattend.xml'))) {
        if (Test-Path -LiteralPath $p) { Remove-Item -LiteralPath $p -Recurse -Force }
    }
    New-Item -ItemType Directory -Force -Path $panther | Out-Null
    Copy-Item -LiteralPath (Get-RootPath ([string] $script:Pending.personalize.unattend)) -Destination (Join-Path $panther 'unattend.xml') -Force
    Add-Step 'answer_file' $true 'Windows\Panther\unattend.xml'
}

# A golden image may carry a sealed DMS agent (no identity, an image enrolment token). Where DMS itself brings the PC back (re-image,
# the captured reference PC, a USB kit) the bootstrap enrols it with its own token: the seal and the image token are removed from the
# applied Windows so the sealed agent cannot enrol first as a new device.
function Clear-SealedAgent([string] $windowsRoot) {
    $dms = Join-Path $windowsRoot "ProgramData\DMS"
    $removed = @()
    foreach ($name in @("seal.json", "seal-pending.json", "enrollment-token.txt")) {
        $p = Join-Path $dms $name
        if (Test-Path -LiteralPath $p) { Remove-Item -LiteralPath $p -Force; $removed += $name }
    }
    if ($removed.Count -gt 0) { Add-Step "sealed_agent" $true ("removed " + ($removed -join ", ")) }
}

# SetupComplete.cmd is the fast path to the bootstrap (Windows skips it when an OEM product key is used, so the answer file also
# registers a scheduled task that does the same).
function Set-SetupComplete([string] $windowsRoot) {
    Clear-SealedAgent $windowsRoot
    $scripts = Join-Path $windowsRoot 'Windows\Setup\Scripts'
    New-Item -ItemType Directory -Force -Path $scripts | Out-Null
    $bootstrap = '%SystemDrive%\DMSRecovery\' + ([string] $script:Pending.personalize.bootstrap).TrimStart('\') + '\imaging-bootstrap.ps1'
    $cmd = "@echo off`r`nrem DMS: re-install the DMS agent and report the re-image (also started by the DMS\Bootstrap task).`r`n" +
        "powershell.exe -NoProfile -ExecutionPolicy Bypass -File `"$bootstrap`" -Source SetupComplete`r`n"
    [System.IO.File]::WriteAllText((Join-Path $scripts 'SetupComplete.cmd'), $cmd, (New-Object System.Text.ASCIIEncoding))
    Add-Step 'setup_complete' $true 'Windows\Setup\Scripts\SetupComplete.cmd'
}

function Set-ImageMarker([string] $windowsRoot) {
    $marker = $script:Pending.personalize.marker
    if (-not $marker) { return }
    $hive = Join-Path $windowsRoot 'Windows\System32\config\SOFTWARE'
    $r = Invoke-Tool 'reg.exe' @('load', 'HKLM\DMSIMAGE', $hive)
    if ($r.ExitCode -ne 0) { Add-Step 'image_marker' $false "reg load exit $($r.ExitCode)"; return }
    try {
        foreach ($p in $marker.PSObject.Properties) {
            Invoke-Tool 'reg.exe' @('add', 'HKLM\DMSIMAGE\DMS\Image', '/v', $p.Name, '/t', 'REG_SZ', '/d', [string] $p.Value, '/f') | Out-Null
        }
        Invoke-Tool 'reg.exe' @('add', 'HKLM\DMSIMAGE\DMS\Image', '/v', 'applied_at', '/t', 'REG_SZ', '/d', (Get-Date).ToUniversalTime().ToString('o'), '/f') | Out-Null
    } finally {
        [gc]::Collect()
        Invoke-Tool 'reg.exe' @('unload', 'HKLM\DMSIMAGE') | Out-Null
    }
    Add-Step 'image_marker' $true 'HKLM\SOFTWARE\DMS\Image'
}

# A drive letter nobody uses ("S:"); -Exclude keeps a letter that was just picked for something else.
function Find-FreeLetter([string[]] $Exclude = @()) {
    $used = @([System.IO.DriveInfo]::GetDrives() | ForEach-Object { $_.Name.Substring(0, 1).ToUpperInvariant() })
    $used += @($Exclude | ForEach-Object { $_.Substring(0, 1).ToUpperInvariant() })
    foreach ($l in 'S', 'T', 'U', 'V', 'W', 'R', 'Q', 'P', 'O', 'N', 'M') { if ($used -notcontains $l) { return "$($l):" } }
    return $null
}

# Rebuilds the boot files from the applied Windows. bcdboot keeps the existing entries (so the DMS recovery entry survives) and makes the
# new Windows the default; the old VHD entries of DMS Native Protection are removed. /bootex uses the Windows UEFI CA 2023 boot files.
function Update-BootFiles([string] $windowsRoot) {
    $esp = Find-FreeLetter
    if (-not $esp) { return 'no free drive letter for the EFI system partition' }
    $m = Invoke-Tool 'mountvol.exe' @($esp, '/S')
    if ($m.ExitCode -ne 0) { return "mountvol $esp /S exit $($m.ExitCode)" }
    try {
        $bcdArgs = @((Join-Path $windowsRoot 'Windows'), '/s', $esp, '/f', 'UEFI')
        if ($script:Pending.personalize.boot_ex) { $bcdArgs += "/bootex" }
        $b = Invoke-Tool "bcdboot.exe" $bcdArgs
        if ($b.ExitCode -ne 0) { return "bcdboot exit $($b.ExitCode): $($b.Output.Trim())" }
        $enum = Invoke-Tool 'bcdedit.exe' @('/enum', 'osloader')
        foreach ($id in (Get-VhdLoaderIds $enum.Output)) {
            Invoke-Tool 'bcdedit.exe' @('/delete', $id, '/cleanup') | Out-Null
            Add-Step 'remove_vhd_entry' $true $id
        }
    } finally {
        Invoke-Tool 'mountvol.exe' @($esp, '/D') | Out-Null
    }
    Add-Step 'boot_files' $true ("bcdboot " + $(if ($script:Pending.personalize.boot_ex) { '/bootex (2023 CA)' } else { '(default boot files)' }))
    return $null
}

function Invoke-Personalize {
    $windowsRoot = $HostRoot
    Add-Drivers $windowsRoot
    Set-AnswerFile $windowsRoot
    Set-SetupComplete $windowsRoot
    Set-ImageMarker $windowsRoot
    if ($script:Pending.personalize.bcdboot) {
        $err = Update-BootFiles $windowsRoot
        if ($err) { return "boot files: $err" }
    }
    return $null
}

# ---- state across attempts ----------------------------------------------------------------------------------------------------------------

function Read-State {
    $path = Get-RootPath 'runner-state.json'
    if (Test-Path -LiteralPath $path) {
        try { return Get-Content -LiteralPath $path -Raw | ConvertFrom-Json } catch { }
    }
    return $null
}

function Write-State($state) {
    [System.IO.File]::WriteAllText((Get-RootPath 'runner-state.json'), ($state | ConvertTo-Json -Depth 4), (New-Object System.Text.UTF8Encoding($false)))
}

# After a failed apply the recovery entry becomes the default, so the PC comes back here instead of booting an empty volume.
function Set-BootBackToRecovery($state) {
    $entry = [string] $script:Pending.entry_id
    if (-not $entry) { return }
    if (-not $state.previous_default) { $state | Add-Member -NotePropertyName previous_default -NotePropertyValue (Get-BcdDefault) -Force }
    Write-State $state
    $r = Invoke-Tool 'bcdedit.exe' @('/default', $entry)
    Add-Step 'boot_back' ($r.ExitCode -eq 0) "the next restart starts the recovery again ($entry)"
}

function Restore-BootDefault($state) {
    if ($state -and $state.previous_default -and -not $script:Pending.personalize.bcdboot) {
        $r = Invoke-Tool 'bcdedit.exe' @('/default', [string] $state.previous_default)
        Add-Step 'boot_default' ($r.ExitCode -eq 0) "default entry restored ($($state.previous_default))"
    }
    $path = Get-RootPath 'runner-state.json'
    if (Test-Path -LiteralPath $path) { Remove-Item -LiteralPath $path -Force }
}

# ---- operations ---------------------------------------------------------------------------------------------------------------------------

function Test-ImageRequest {
    $file = [string] $script:Pending.baseline_file
    if ($file -notmatch '^baseline-[A-Za-z0-9_-]{1,40}\.wim$') { Stop-Run "invalid image file name '$file'" $true }
    $image = Get-RootPath ("images\" + $file)
    if (-not (Test-Path -LiteralPath $image)) { Stop-Run "image not found: $image" $true }
    $index = [int] $script:Pending.image_index
    if ($index -lt 1) { Stop-Run 'invalid image index' $true }

    Write-Host 'Verifying the image hash (this reads the whole file)...'
    $actual = (Get-FileHash -LiteralPath $image -Algorithm SHA256).Hash.ToLowerInvariant()
    if ($actual -ne ([string] $script:Pending.baseline_sha256).ToLowerInvariant()) {
        Stop-Run "image hash mismatch (file $actual): the image was changed. Nothing was touched." $true
    }
    Add-Step 'verify_image' $true "SHA-256 $actual"
    $r = Invoke-Tool 'dism.exe' @('/Get-WimInfo', "/WimFile:$image", "/Index:$index")
    if ($r.ExitCode -ne 0) { Stop-Run "DISM cannot read image index $index (exit $($r.ExitCode))" $true }
    Add-Step 'wim_info' $true "image index $index readable"
    return @{ Image = $image; Index = $index }
}

function Test-VolumeReadable {
    $drive = $HostRoot.Substring(0, 2)
    $status = (Invoke-Tool 'manage-bde.exe' @('-status', $drive)).Output
    if ($status -match 'Lock Status:\s+Locked') {
        if ($script:Pending.bitlocker.unlock -eq 'recovery_key') {
            # A secure string, so the typed key is not recorded in the transcript.
            $secure = Read-Host 'BitLocker recovery password (48 digits, with dashes)' -AsSecureString
            $bstr = [System.Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
            try { $key = [System.Runtime.InteropServices.Marshal]::PtrToStringBSTR($bstr) } finally { [System.Runtime.InteropServices.Marshal]::ZeroFreeBSTR($bstr) }
            if ((Invoke-Tool 'manage-bde.exe' @('-unlock', $drive, '-RecoveryPassword', $key)).ExitCode -ne 0) { Stop-Run 'BitLocker unlock failed. Nothing was touched.' $true }
            Add-Step 'bitlocker_unlock' $true 'unlocked with the recovery password'
        } else {
            Stop-Run 'the volume is locked by BitLocker. Nothing was touched; decrypt it or use the attended recovery_key mode.' $true
        }
    } else {
        Add-Step 'bitlocker' $true 'volume readable'
    }
}

function Invoke-Reimage {
    $req = Test-ImageRequest
    Test-VolumeReadable
    if ($script:Pending.personalize) {
        # (The comma binds tighter than +: without the parentheses the array would get a third element, '\imaging-bootstrap.ps1'.)
        foreach ($rel in @(([string] $script:Pending.personalize.unattend), (([string] $script:Pending.personalize.bootstrap) + '\imaging-bootstrap.ps1'))) {
            if (-not (Test-Path -LiteralPath (Get-RootPath $rel))) { Stop-Run "personalization file missing: $rel. Nothing was touched." $true }
        }
        Add-Step 'personalize_files' $true 'answer file and bootstrap present'
        # Update-BootFiles needs the EFI system partition (bcdboot /f UEFI): refuse before anything is deleted on a PC that boots another way.
        if ($script:Pending.personalize.bcdboot) {
            $fw = Get-FirmwareType
            if ($fw -ne 'UEFI') { Stop-Run "the firmware type is '$fw', not UEFI: the boot files cannot be rebuilt here. Nothing was touched." $true }
            Add-Step 'firmware' $true 'UEFI'
        }
    }

    $state = Read-State
    if (-not $state) { $state = [pscustomobject]@{ nonce = $script:Pending.nonce; attempts = 0 } }
    if ($state.nonce -ne $script:Pending.nonce) { $state = [pscustomobject]@{ nonce = $script:Pending.nonce; attempts = 0 } }
    $state.attempts = [int] $state.attempts + 1
    $script:Attempt = $state.attempts
    Write-State $state
    if ($state.attempts -gt 3) {
        Stop-Run 'the re-image failed 3 times; staying at the command prompt. The image is in \DMSRecovery\images (see the header for a manual apply).' $false
    }

    # THE POINT OF NO RETURN. From here every failure, including an unexpected exception, makes the recovery entry the default again
    # so the PC returns to this runner instead of stopping at a prompt with an unbootable volume (attempts are capped above).
    $script:PurgeStarted = $true
    $script:State = $state
    try {
        Write-Result $false 'interrupted: the volume is being cleared, the image has not been applied yet' $true
        $err = Clear-Volume
        if ($err) {
            Set-BootBackToRecovery $state
            Stop-Run "purge failed: $err. The volume may be partly cleared; the next restart tries again." $true
        }
        Add-Step 'purge' $true ('kept: ' + ((Get-KeepNames) -join ', '))

        $applied = $false
        for ($try = 1; $try -le 2 -and -not $applied; $try++) {
            $r = Invoke-Tool 'dism.exe' @('/Apply-Image', "/ImageFile:$($req.Image)", "/Index:$($req.Index)", "/ApplyDir:$HostRoot", '/Verify', "/LogPath:$(Join-Path $script:LogDir 'dism-apply.log')")
            $applied = $r.ExitCode -eq 0
            Add-Step 'apply_image' $applied "try $try, DISM exit $($r.ExitCode)"
        }
        if (-not $applied) {
            Set-BootBackToRecovery $state
            Stop-Run 'DISM could not apply the image twice. The volume is NOT bootable; the next restart tries again.' $true
        }

        if ($script:Pending.personalize) {
            $err = Invoke-Personalize
            if ($err) {
                Set-BootBackToRecovery $state
                Stop-Run "personalization failed: $err. The next restart tries again." $true
            }
        }

        if ($script:Pending.bitlocker.state -ne 'off' -and $script:Pending.bitlocker.suspended) {
            $r = Invoke-Tool 'manage-bde.exe' @('-protectors', '-disable', $HostRoot.Substring(0, 2), '-RebootCount', '1')
            Add-Step 'bitlocker_suspend_again' ($r.ExitCode -eq 0) "manage-bde exit $($r.ExitCode)"
        }

        Restore-BootDefault $state
        Write-Result $true $(if ($script:Pending.personalize) { 'image applied and personalized' } else { 'image applied' }) $true
        Write-Host 'DMS recovery finished. Restarting into Windows...'
        Restart-Pc 5
    } catch {
        Stop-AfterCrash $_.Exception.Message
    }
}

# An unexpected exception: after the purge the recovery entry becomes the default again (best effort); either way the PC restarts after the countdown.
function Stop-AfterCrash([string] $why) {
    Add-Step 'unexpected_error' $false $why
    if ($script:PurgeStarted -and $script:State) {
        try { Set-BootBackToRecovery $script:State } catch { Add-Step 'boot_back' $false "could not set the recovery entry as the default: $($_.Exception.Message)" }
        Stop-Run "unexpected error after the purge: $why. The volume may be NOT bootable; the next restart tries again." $true
    } else {
        Stop-Run "unexpected error: $why. Nothing more was changed." $true
    }
}

function Invoke-Capture {
    $id = [string] $script:Pending.capture_id
    if ($id -notmatch '^[A-Za-z0-9_-]{1,40}$') { Stop-Run "invalid capture id '$id'" $true }
    Test-VolumeReadable
    $target = Get-RootPath "images\capture-$id.wim"
    if (Test-Path -LiteralPath $target) { Stop-Run "a capture named $id already exists. Nothing was touched." $true }

    # The exclusion list keeps the recovery folder, paging files and restore points out of the image.
    $config = Join-Path $env:TEMP 'dms-wimscript.ini'
    $ini = "[ExclusionList]`r`n\DMSRecovery`r`n\DMSNative`r`n\pagefile.sys`r`n\hiberfil.sys`r`n\swapfile.sys`r`n\System Volume Information`r`n\`$Recycle.Bin`r`n\Windows\CSC`r`n`r`n[CompressionExclusionList]`r`n*.mp3`r`n*.zip`r`n*.cab`r`n"
    [System.IO.File]::WriteAllText($config, $ini, (New-Object System.Text.UnicodeEncoding($false, $true)))
    # A double quote would break the /Name: argument (Windows PowerShell 5.1 does not escape it for native programs).
    $name = ([string] $script:Pending.capture_name) -replace '"', "'"
    if (-not $name.Trim()) { $name = "DMS capture $id" }
    Write-Result $false 'capturing' $null
    $r = Invoke-Tool 'dism.exe' @('/Capture-Image', "/ImageFile:$target", "/CaptureDir:$HostRoot", "/Name:$name", '/Compress:max', '/CheckIntegrity', "/ConfigFile:$config", "/LogPath:$(Join-Path $script:LogDir 'dism-capture.log')")
    if ($r.ExitCode -ne 0) {
        if (Test-Path -LiteralPath $target) { Remove-Item -LiteralPath $target -Force }
        Stop-Run "DISM /Capture-Image failed (exit $($r.ExitCode)). The volume was not changed." $true
    }
    $sha = (Get-FileHash -LiteralPath $target -Algorithm SHA256).Hash.ToLowerInvariant()
    $script:Extra['capture_file'] = "capture-$id.wim"
    $script:Extra['capture_sha256'] = $sha
    $script:Extra['capture_size_bytes'] = (Get-Item -LiteralPath $target).Length
    Add-Step 'capture' $true "capture-$id.wim, SHA-256 $sha"

    # Only now (so it is not in the image): the reference PC's own answer file and bootstrap, so it comes back as itself.
    if ($script:Pending.personalize) {
        Set-AnswerFile $HostRoot
        Set-SetupComplete $HostRoot
    }
    Write-Result $true 'captured' $null
    Restart-Pc 5
}

# ---- bare metal (USB kit) -----------------------------------------------------------------------------------------------------------------

# Internal disks only (NVMe, SATA, SAS, RAID, SCSI), never USB or the stick itself.
function Get-InternalDisks {
    return @(Get-Disk | Where-Object { $_.BusType -in @('NVMe', 'SATA', 'SAS', 'RAID', 'SCSI', 'ATA') -and -not $_.IsBoot -and $_.Size -gt 30GB } | Sort-Object Number)
}

# The number of the disk that holds a drive ("E:\"), or $null when it cannot be told.
function Get-DiskNumberOfDrive([string] $drive) {
    try { return [int] (Get-Partition -DriveLetter $drive.Substring(0, 1) -ErrorAction Stop | Select-Object -First 1).DiskNumber } catch { return $null }
}

# True when a volume of the disk holds \DMSKit (the stick or a copy of it).
function Test-DiskHoldsKit([int] $diskNumber) {
    foreach ($p in @(Get-Partition -DiskNumber $diskNumber -ErrorAction SilentlyContinue)) {
        $l = [string] $p.DriveLetter
        if ($l -match '^[A-Za-z]$' -and (Test-Path -LiteralPath ($l + ':\DMSKit'))) { return $true }
    }
    return $false
}

# The disks that may be erased: internal disks without the kit. $null when the disk of the kit cannot be found (then nothing is erased).
function Get-BareMetalDisks([string] $kitRoot) {
    $kitDisk = Get-DiskNumberOfDrive $kitRoot
    if ($null -eq $kitDisk) { return $null }
    $ok = @()
    foreach ($d in @(Get-InternalDisks)) {
        if ($d.Number -eq $kitDisk) { Write-Host "Disk $($d.Number) holds the kit and is never erased."; continue }
        if (Test-DiskHoldsKit $d.Number) { Write-Host "Disk $($d.Number) holds a DMSKit folder and is not offered."; continue }
        $ok += $d
    }
    return , $ok
}

# True when the volume with this drive letter lies on this disk and has this label (the letters diskpart assigned are the ones we use).
function Test-DiskLetter([int] $diskNumber, [string] $letter, [string] $label) {
    $l = $letter.Substring(0, 1)
    $part = @(Get-Partition -DiskNumber $diskNumber -ErrorAction SilentlyContinue | Where-Object { [string] $_.DriveLetter -eq $l }) | Select-Object -First 1
    if (-not $part) { return $false }
    $vol = Get-Volume -DriveLetter $l -ErrorAction SilentlyContinue
    return [bool] ($vol -and $vol.FileSystemLabel -eq $label)
}

# GPT layout: EFI system partition, MSR, Windows. $null when it worked, otherwise why not (diskpart's exit code and text, then the letters are checked).
function New-KitDiskLayout([int] $diskNumber, [string] $espLetter, [string] $winLetter) {
    $script = "select disk $diskNumber`r`nclean`r`nconvert gpt`r`ncreate partition efi size=260`r`nformat quick fs=fat32 label=System`r`nassign letter=$($espLetter.Substring(0, 1))`r`ncreate partition msr size=16`r`ncreate partition primary`r`nformat quick fs=ntfs label=Windows`r`nassign letter=$($winLetter.Substring(0, 1))`r`nexit`r`n"
    $scriptFile = Join-Path $env:TEMP 'dms-diskpart.txt'
    [System.IO.File]::WriteAllText($scriptFile, $script, (New-Object System.Text.ASCIIEncoding))
    $r = Invoke-Tool 'diskpart.exe' @('/s', $scriptFile)
    if ($r.ExitCode -ne 0) { return "diskpart exit $($r.ExitCode)" }
    if ($r.Output -match '(?i)DiskPart has encountered an error|Virtual Disk Service error|not valid|no disk specified|is not a valid') { return 'diskpart reported an error: ' + $r.Output.Trim() }
    for ($i = 0; $i -lt 10; $i++) {
        if ((Test-DiskLetter $diskNumber $espLetter 'System') -and (Test-DiskLetter $diskNumber $winLetter 'Windows')) { return $null }
        Start-Sleep -Seconds 2
    }
    return "disk $diskNumber does not show the new volumes as $espLetter (System) and $winLetter (Windows)"
}

# Placeholder serial numbers that OEMs leave in the firmware: not a name.
function Test-PlaceholderSerial([string] $serial) {
    $s = $serial.Trim()
    if (-not $s -or $s -match '^0+$') { return $true }
    return @('to be filled by o.e.m.', 'default string', 'system serial number', 'none', 'not specified', 'o.e.m.', 'n/a') -contains $s.ToLowerInvariant()
}

# Facts of this PC for the name and the driver pack. Each query may fail on its own; none may stop the imaging.
function Get-KitHardware {
    $hw = [pscustomobject]@{ Serial = ''; Mac = ''; Manufacturer = ''; Model = ''; Sku = '' }
    try { $hw.Serial = [string] (Get-CimInstance Win32_BIOS -ErrorAction Stop).SerialNumber } catch { }
    try { $hw.Mac = [string] (Get-CimInstance Win32_NetworkAdapter -Filter 'PhysicalAdapter=True' -ErrorAction Stop | Where-Object { $_.MACAddress } | Select-Object -First 1).MACAddress } catch { }
    try {
        $cs = Get-CimInstance Win32_ComputerSystem -ErrorAction Stop
        $hw.Manufacturer = [string] $cs.Manufacturer
        $hw.Model = [string] $cs.Model
        $hw.Sku = [string] $cs.SystemSKUNumber
    } catch { }
    return $hw
}

# 20 letters and digits from a cryptographic random generator, plus a suffix that satisfies complexity rules.
function New-LocalAdminPassword {
    $chars = [char[]]((48..57) + (65..90) + (97..122))
    $limit = 256 - (256 % $chars.Length)
    $rng = New-Object System.Security.Cryptography.RNGCryptoServiceProvider
    try {
        $sb = New-Object System.Text.StringBuilder
        $buf = New-Object byte[] 1
        while ($sb.Length -lt 20) {
            $rng.GetBytes($buf)
            if ($buf[0] -lt $limit) { [void] $sb.Append($chars[$buf[0] % $chars.Length]) }
        }
        return $sb.ToString() + '#9a'
    } finally { $rng.Dispose() }
}

# A failure in bare-metal mode. An unattended kit restarts after a countdown (nobody is there to read the prompt); an attended one waits.
function Stop-BareMetal([string] $message, $kit) {
    Write-Host $message -ForegroundColor Yellow
    if ($kit -and $kit.unattended_wipe) {
        Write-Host 'Unattended kit: restarting in 60 seconds.'
        Start-Sleep -Seconds 60
        Invoke-Tool 'wpeutil.exe' @('reboot') | Out-Null
        exit 0
    }
    Write-Host 'Staying at the command prompt. Restart with: wpeutil reboot'
    exit $script:StayCode
}

# The computer name from the kit pattern: PREFIX{serial} | PREFIX{mac} | PREFIX{n:3}; letters, digits and dashes, at most 15 characters.
function Get-KitComputerName([string] $pattern, [string] $serial, [string] $mac, [int] $counter) {
    if ($pattern -notmatch '^([A-Za-z0-9-]{1,10})\{(serial|mac|n:([1-4]))\}$') { return $null }
    $prefix = $Matches[1]
    $macPart = (($mac -replace '[^A-Fa-f0-9]', '') -replace '^.*(.{6})$', '$1')
    $value = switch -regex ($Matches[2]) {
        # A placeholder serial ("To Be Filled By O.E.M.") is no name: the MAC address stands in, then a random number.
        '^serial$' { if (Test-PlaceholderSerial $serial) { $macPart } else { ($serial -replace '[^A-Za-z0-9]', '') } }
        '^mac$' { $macPart }
        default { $counter.ToString().PadLeft([int] $Matches[3], '0') }
    }
    if (-not $value) { $value = (Get-Random -Minimum 100000 -Maximum 999999).ToString() }
    $name = ($prefix + $value).ToUpperInvariant()
    if ($name.Length -gt 15) { $name = $name.Substring(0, 15) }
    return $name.TrimEnd('-')
}

# The driver pack of this model from the kit's drivers.json (manufacturer + model, SKU when the pack names one).
function Select-KitDriverPack($manifest, [string] $manufacturer, [string] $model, [string] $sku) {
    foreach ($p in @($manifest)) {
        if (-not $p) { continue }
        if ($p.manufacturer.Trim().ToLowerInvariant() -ne $manufacturer.Trim().ToLowerInvariant()) { continue }
        if ($p.model.Trim().ToLowerInvariant() -ne $model.Trim().ToLowerInvariant()) { continue }
        if ($p.sku -and $p.sku.Trim().ToLowerInvariant() -ne $sku.Trim().ToLowerInvariant()) { continue }
        return $p
    }
    return $null
}

function Invoke-BareMetal {
    $kitDir = Join-Path $KitRoot 'DMSKit'
    $kit = Get-Content -LiteralPath (Join-Path $kitDir 'kit.json') -Raw -Encoding UTF8 | ConvertFrom-Json
    $script:Kit = $kit
    Write-Host ''
    Write-Host "DMS imaging kit '$($kit.name)': $($kit.image.image_name) v$($kit.image.version)" -ForegroundColor Cyan

    # The boot files are built for UEFI: say no before anything is erased.
    $fw = Get-FirmwareType
    if ($fw -ne 'UEFI') { Stop-BareMetal "This PC does not boot in UEFI mode (firmware type '$fw'); the kit images UEFI PCs only. Nothing was changed." $kit }

    # A PC this stick already imaged (the firmware booted the stick again): never erase it again by itself.
    foreach ($d in [System.IO.DriveInfo]::GetDrives()) {
        if ($d.DriveType -eq 'Fixed' -and $d.IsReady -and (Test-Path -LiteralPath (Join-Path $d.Name 'DMSRecovery\kit-done.json'))) {
            Write-Host "This PC was already imaged by a DMS kit. Remove the stick and restart. To image it again anyway, type AGAIN." -ForegroundColor Yellow
            # Nobody answers at an unattended kit: it never erases an imaged PC again by itself.
            if ($kit.unattended_wipe) { Stop-BareMetal 'Unattended kit: this PC is already imaged, nothing was changed.' $kit }
            if ((Read-Host) -ne 'AGAIN') { Invoke-Tool 'wpeutil.exe' @('reboot') | Out-Null; exit 0 }
        }
    }

    # Everything that is read from the firmware comes before the disk is erased, and none of it is fatal.
    $hw = Get-KitHardware

    $disks = Get-BareMetalDisks $KitRoot
    if ($null -eq $disks) { Stop-BareMetal "The disk that holds the kit ($KitRoot) cannot be found, so no disk is safe to erase. Nothing was changed." $kit }
    if ($disks.Count -eq 0) { Stop-BareMetal 'No internal disk found (a storage driver may be missing from this WinPE). Nothing was changed.' $kit }
    $disk = $null
    if ($disks.Count -eq 1 -and $kit.unattended_wipe) {
        $disk = $disks[0]
        Write-Host "Erasing disk $($disk.Number) ($($disk.FriendlyName), $([math]::Round($disk.Size / 1GB)) GB) in 15 seconds. Remove power now to stop." -ForegroundColor Yellow
        Start-Sleep -Seconds 15
    } else {
        $disks | ForEach-Object { Write-Host ("  disk {0}: {1}, {2} GB, {3}" -f $_.Number, $_.FriendlyName, [math]::Round($_.Size / 1GB), $_.BusType) }
        $answer = Read-Host 'Type the number of the disk to ERASE and image (anything else stops)'
        $disk = $disks | Where-Object { [string] $_.Number -eq $answer } | Select-Object -First 1
        if (-not $disk) { Stop-BareMetal 'Stopped: nothing was changed.' $kit }
        if ((Read-Host "Type ERASE to confirm that everything on disk $($disk.Number) is deleted") -ne 'ERASE') { Stop-BareMetal 'Stopped: nothing was changed.' $kit }
    }

    $image = Join-Path $kitDir 'image\install.wim'
    Write-Host 'Verifying the image (this reads the whole file)...'
    if ((Get-FileHash -LiteralPath $image -Algorithm SHA256).Hash.ToLowerInvariant() -ne ([string] $kit.image.sha256).ToLowerInvariant()) { Stop-BareMetal 'The image on the stick is damaged (hash mismatch). Nothing was changed.' $kit }

    # Free drive letters, not S: and W: (a letter may be taken by a USB disk): checked on the disk after diskpart.
    $espLetter = Find-FreeLetter
    $winLetter = if ($espLetter) { Find-FreeLetter -Exclude @($espLetter) } else { $null }
    if (-not $espLetter -or -not $winLetter) { Stop-BareMetal 'No free drive letters. Nothing was changed.' $kit }
    $err = New-KitDiskLayout $disk.Number $espLetter $winLetter
    if ($err) { Stop-BareMetal "Partitioning failed: $err" $kit }
    $winRoot = $winLetter + '\'
    $script:LogDir = $winRoot + 'DMSRecovery\logs'
    New-Item -ItemType Directory -Force -Path $script:LogDir | Out-Null
    # DISM's scratch space on the new Windows volume, not on the RAM disk (X:).
    $scratch = $winRoot + 'DMSRecovery\scratch'
    New-Item -ItemType Directory -Force -Path $scratch | Out-Null

    Write-Host 'Applying the image...'
    $r = Invoke-Tool 'dism.exe' @('/Apply-Image', "/ImageFile:$image", "/Index:$([int] $kit.image.index)", "/ApplyDir:$winRoot", "/ScratchDir:$scratch", "/LogPath:$(Join-Path $script:LogDir 'dism-apply.log')")
    if ($r.ExitCode -ne 0) { Stop-BareMetal "DISM /Apply-Image failed ($($r.ExitCode)). Boot the stick again to retry." $kit }

    # The counter moves only for an image that was applied.
    $counterFile = Join-Path $kitDir 'counter.txt'
    $counter = 1
    if (Test-Path -LiteralPath $counterFile) { [int]::TryParse((Get-Content -LiteralPath $counterFile -Raw).Trim(), [ref] $counter) | Out-Null }
    try { Set-Content -LiteralPath $counterFile -Value ($counter + 1) -Encoding ASCII } catch { Add-Step 'counter' $false "counter.txt not written: $($_.Exception.Message)" }

    # A driver pack that does not install must not stop the PC from coming up: the step is recorded.
    try {
        $manifestPath = Join-Path $kitDir 'drivers\drivers.json'
        $pack = if (Test-Path -LiteralPath $manifestPath) { Select-KitDriverPack (Get-Content -LiteralPath $manifestPath -Raw -Encoding UTF8 | ConvertFrom-Json) $hw.Manufacturer $hw.Model $hw.Sku } else { $null }
        if ($pack) {
            $dir = $winRoot + 'DMSRecovery\drivers-tmp'
            Expand-Archive -LiteralPath (Join-Path $kitDir ('drivers\' + $pack.file)) -DestinationPath $dir -Force
            $r = Invoke-Tool 'dism.exe' @("/Image:$winRoot", '/Add-Driver', "/Driver:$dir", '/Recurse', "/ScratchDir:$scratch", "/LogPath:$(Join-Path $script:LogDir 'dism-drivers.log')")
            Add-Step 'drivers' ($r.ExitCode -eq 0) "$($hw.Manufacturer) $($hw.Model): dism /Add-Driver exit $($r.ExitCode)"
        } else {
            Add-Step 'drivers' $true 'no driver pack for this model'
        }
    } catch {
        Add-Step 'drivers' $false "driver pack not installed: $($_.Exception.Message)"
    }
    foreach ($p in @(($winRoot + 'DMSRecovery\drivers-tmp'), $scratch)) {
        if (Test-Path -LiteralPath $p) { try { Remove-TreeNoFollow $p } catch { } }
    }

    $name = Get-KitComputerName ([string] $kit.name_pattern) $hw.Serial $hw.Mac $counter
    if (-not $name) { Stop-BareMetal "The computer name pattern '$($kit.name_pattern)' is not valid. Boot the stick again to retry." $kit }
    $password = New-LocalAdminPassword
    $encoded = [Convert]::ToBase64String([System.Text.Encoding]::Unicode.GetBytes($password + 'Password'))
    $xml = [string] $kit.unattend_template
    if (-not $xml) { Stop-BareMetal 'The kit has no answer file template. Boot the stick again to retry.' $kit }
    # String.Replace throws on an empty search text: only the placeholders the kit names are replaced.
    if ([string] $kit.unattend_name_placeholder) { $xml = $xml.Replace([string] $kit.unattend_name_placeholder, $name) }
    if ([string] $kit.unattend_password_placeholder) { $xml = $xml.Replace([string] $kit.unattend_password_placeholder, $encoded) }
    New-Item -ItemType Directory -Force -Path ($winRoot + 'Windows\Panther') | Out-Null
    [System.IO.File]::WriteAllText(($winRoot + 'Windows\Panther\unattend.xml'), $xml, (New-Object System.Text.UTF8Encoding($false)))

    New-Item -ItemType Directory -Force -Path ($winRoot + 'DMSRecovery\stage') | Out-Null
    $r = Invoke-Tool 'robocopy.exe' @((Join-Path $kitDir 'bootstrap'), ($winRoot + 'DMSRecovery\stage\bootstrap'), '/E', '/NFL', '/NDL', '/NJH', '/NJS')
    if ($r.ExitCode -ge 8) { Stop-BareMetal "Copying the bootstrap failed (robocopy $($r.ExitCode)). Boot the stick again to retry." $kit }
    $script:Pending = [pscustomobject]@{ personalize = [pscustomobject]@{ bootstrap = 'stage\bootstrap'; boot_ex = ($kit.winpe.boot_signer -eq 'uefi2023'); bcdboot = $true; marker = [pscustomobject]@{ image_id = $kit.image.image_id; version = [string] $kit.image.version; version_id = $kit.image.version_id; kit_id = $kit.kit_id } } }
    Set-SetupComplete $winRoot
    Set-ImageMarker $winRoot

    $bcd = @(($winRoot + 'Windows'), '/s', $espLetter, '/f', 'UEFI')
    if ($script:Pending.personalize.boot_ex) { $bcd += '/bootex' }
    $r = Invoke-Tool 'bcdboot.exe' $bcd
    if ($r.ExitCode -ne 0) { Stop-BareMetal "bcdboot failed ($($r.ExitCode)). Boot the stick again to retry." $kit }

    ([ordered]@{ kit_id = $kit.kit_id; computer_name = $name; imaged_at = (Get-Date).ToUniversalTime().ToString('o') } | ConvertTo-Json) | Set-Content -LiteralPath ($winRoot + 'DMSRecovery\kit-done.json') -Encoding UTF8
    Write-Host ''
    Write-Host "Done: this PC becomes $name. Remove the USB stick now; restarting in 30 seconds." -ForegroundColor Green
    Start-Sleep -Seconds 30
    Invoke-Tool 'wpeutil.exe' @('reboot') | Out-Null
    exit 0
}

# ---- main ---------------------------------------------------------------------------------------------------------------------------------

if ($NoMain) { return }

# Whatever goes wrong below, the PC restarts after a countdown instead of waiting at a prompt (after the purge, Invoke-Reimage makes the
# recovery entry the default first).
try {
    if ($KitRoot) { Invoke-BareMetal }

    if (-not $HostRoot) {
        $volumes = @(Find-RequestVolumes)
        if ($volumes.Count -gt 1) {
            # Which volume the request belongs to cannot be told: nothing is changed on any of them.
            foreach ($v in $volumes) { try { Add-Content -LiteralPath (Join-Path $v 'DMSRecovery\logs\runner-refused.log') -Value ("{0} several volumes carry a pending-op.json ({1}); nothing was changed" -f (Get-Date).ToString('s'), ($volumes -join ', ')) } catch { } }
            Write-Host ("DMS recovery: several volumes carry a pending-op.json ({0}); nothing was changed." -f ($volumes -join ', '))
            Restart-Pc 30
        }
        if ($volumes.Count -eq 1) { $HostRoot = $volumes[0] }
    }
    if (-not $HostRoot) { Write-Host 'DMS recovery: no pending request found.'; exit 0 }

    $script:LogDir = Get-RootPath 'logs'
    New-Item -ItemType Directory -Force -Path $script:LogDir | Out-Null
    try { Start-Transcript -LiteralPath (Join-Path $script:LogDir ("runner-{0}.log" -f (Get-Date -Format 'yyyyMMdd-HHmmss'))) | Out-Null } catch { }

    try {
        $script:Pending = Get-Content -LiteralPath (Get-RootPath 'pending-op.json') -Raw -Encoding UTF8 | ConvertFrom-Json
    } catch { Stop-Run "pending-op.json cannot be read: $($_.Exception.Message)" $true }
    if ([string]::IsNullOrWhiteSpace($script:Pending.nonce)) { Stop-Run 'the request has no nonce' $true }
    Add-Step 'read_request' $true ("op {0}, image {1}, host {2}, runner {3}" -f $script:Pending.op, $script:Pending.baseline_id, $HostRoot.Substring(0, 2), $script:RunnerVersion)
    $identity = Test-HostIdentity $HostRoot $script:Pending
    if ($identity) { Stop-Run "refused: $identity. Nothing was changed." $true }
    Write-Result $false 'running' $null

    switch ([string] $script:Pending.op) {
        'boot_once' {
            Add-Step 'shell' $true 'emergency recovery shell; nothing is changed. Tools: diskpart, bcdedit, dism, manage-bde, powershell. Restart with: wpeutil reboot'
            Write-Result $true 'boot_once shell started' $null
            exit 0
        }
        'reimage' { Invoke-Reimage }
        'capture' { Invoke-Capture }
        default { Stop-Run "unknown op '$($script:Pending.op)'" $true }
    }
} catch {
    if ($KitRoot) { Stop-BareMetal "unexpected error: $($_.Exception.Message)" $script:Kit }
    Stop-AfterCrash $_.Exception.Message
}
