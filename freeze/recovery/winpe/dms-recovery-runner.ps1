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
    fails, the recovery entry becomes the default boot entry so the PC comes back here (at most 3 attempts, then it stays at the prompt), and the
    image is still in \DMSRecovery\images. Manual re-apply: dism /Apply-Image /ImageFile:<drive>:\DMSRecovery\images\<file> /Index:<n> /ApplyDir:<drive>:\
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
$script:RunnerVersion = '2'
$script:Steps = New-Object System.Collections.Generic.List[object]
$script:Started = (Get-Date).ToUniversalTime().ToString('o')
$script:Pending = $null
$script:Attempt = 1
$script:LogDir = $null
$script:Extra = [ordered]@{}

# ---- plumbing ---------------------------------------------------------------------------------------------------------------------------------

# Every external program goes through here (tests replace it).
function Invoke-Tool([string] $FilePath, [string[]] $Arguments) {
    $output = & $FilePath @Arguments 2>&1 | Out-String
    $code = $LASTEXITCODE
    if ($script:LogDir) {
        try { Add-Content -LiteralPath (Join-Path $script:LogDir 'tools.log') -Value ("> {0} {1}`r`n{2}exit {3}`r`n" -f $FilePath, ($Arguments -join ' '), $output, $code) } catch { }
    }
    return [pscustomobject]@{ ExitCode = $code; Output = $output }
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
    Write-Result $false $message $null
    if ($reboot) { Restart-Pc 10 }
    Write-Host 'Staying at the command prompt. Restart with: wpeutil reboot'
    exit 1
}

function Get-RootPath([string] $relative) { return (Join-Path $HostRoot ('DMSRecovery\' + $relative.TrimStart('\'))) }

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
            if ($item.Attributes -band [System.IO.FileAttributes]::ReparsePoint) {
                if ($item.PSIsContainer) { [System.IO.Directory]::Delete($item.FullName, $false) } else { [System.IO.File]::Delete($item.FullName) }
            } else {
                Remove-Item -LiteralPath $item.FullName -Recurse -Force -ErrorAction Stop
            }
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

function Find-FreeLetter {
    $used = @([System.IO.DriveInfo]::GetDrives() | ForEach-Object { $_.Name.Substring(0, 1).ToUpperInvariant() })
    foreach ($l in 'S', 'T', 'U', 'V', 'W', 'R', 'Q', 'P') { if ($used -notcontains $l) { return "$($l):" } }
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
            $key = Read-Host 'BitLocker recovery password (48 digits, with dashes)'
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
        foreach ($rel in @([string] $script:Pending.personalize.unattend, ([string] $script:Pending.personalize.bootstrap) + '\imaging-bootstrap.ps1')) {
            if (-not (Test-Path -LiteralPath (Get-RootPath $rel))) { Stop-Run "personalization file missing: $rel. Nothing was touched." $true }
        }
        Add-Step 'personalize_files' $true 'answer file and bootstrap present'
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

    # THE POINT OF NO RETURN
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
    $name = [string] $script:Pending.capture_name
    if (-not $name) { $name = "DMS capture $id" }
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

# The computer name from the kit pattern: PREFIX{serial} | PREFIX{mac} | PREFIX{n:3}; letters, digits and dashes, at most 15 characters.
function Get-KitComputerName([string] $pattern, [string] $serial, [string] $mac, [int] $counter) {
    if ($pattern -notmatch '^([A-Za-z0-9-]{1,10})\{(serial|mac|n:([1-4]))\}$') { return $null }
    $prefix = $Matches[1]
    $value = switch -regex ($Matches[2]) {
        '^serial$' { ($serial -replace '[^A-Za-z0-9]', '') }
        '^mac$' { (($mac -replace '[^A-Fa-f0-9]', '') -replace '^.*(.{6})$', '$1') }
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
    $kit = Get-Content -LiteralPath (Join-Path $kitDir 'kit.json') -Raw | ConvertFrom-Json
    Write-Host ''
    Write-Host "DMS imaging kit '$($kit.name)': $($kit.image.image_name) v$($kit.image.version)" -ForegroundColor Cyan

    # A PC this stick already imaged (the firmware booted the stick again): never erase it again by itself.
    foreach ($d in [System.IO.DriveInfo]::GetDrives()) {
        if ($d.DriveType -eq 'Fixed' -and $d.IsReady -and (Test-Path -LiteralPath (Join-Path $d.Name 'DMSRecovery\kit-done.json'))) {
            Write-Host "This PC was already imaged by a DMS kit. Remove the stick and restart. To image it again anyway, type AGAIN." -ForegroundColor Yellow
            if ((Read-Host) -ne 'AGAIN') { Invoke-Tool 'wpeutil.exe' @('reboot') | Out-Null; exit 0 }
        }
    }

    $disks = Get-InternalDisks
    if ($disks.Count -eq 0) { Write-Host 'No internal disk found (a storage driver may be missing from this WinPE).'; exit 1 }
    $disk = $null
    if ($disks.Count -eq 1 -and $kit.unattended_wipe) {
        $disk = $disks[0]
        Write-Host "Erasing disk $($disk.Number) ($($disk.FriendlyName), $([math]::Round($disk.Size / 1GB)) GB) in 15 seconds. Remove power now to stop." -ForegroundColor Yellow
        Start-Sleep -Seconds 15
    } else {
        $disks | ForEach-Object { Write-Host ("  disk {0}: {1}, {2} GB, {3}" -f $_.Number, $_.FriendlyName, [math]::Round($_.Size / 1GB), $_.BusType) }
        $answer = Read-Host 'Type the number of the disk to ERASE and image (anything else stops)'
        $disk = $disks | Where-Object { [string] $_.Number -eq $answer } | Select-Object -First 1
        if (-not $disk) { Write-Host 'Stopped: nothing was changed.'; exit 1 }
        if ((Read-Host "Type ERASE to confirm that everything on disk $($disk.Number) is deleted") -ne 'ERASE') { Write-Host 'Stopped: nothing was changed.'; exit 1 }
    }

    $image = Join-Path $kitDir 'image\install.wim'
    Write-Host 'Verifying the image (this reads the whole file)...'
    if ((Get-FileHash -LiteralPath $image -Algorithm SHA256).Hash.ToLowerInvariant() -ne ([string] $kit.image.sha256).ToLowerInvariant()) { Write-Host 'The image on the stick is damaged (hash mismatch). Nothing was changed.'; exit 1 }

    # GPT: EFI system partition (S:), MSR, Windows (W:)
    $script = "select disk $($disk.Number)`r`nclean`r`nconvert gpt`r`ncreate partition efi size=260`r`nformat quick fs=fat32 label=System`r`nassign letter=S`r`ncreate partition msr size=16`r`ncreate partition primary`r`nformat quick fs=ntfs label=Windows`r`nassign letter=W`r`nexit`r`n"
    $scriptFile = Join-Path $env:TEMP 'dms-diskpart.txt'
    [System.IO.File]::WriteAllText($scriptFile, $script, (New-Object System.Text.ASCIIEncoding))
    $r = Invoke-Tool 'diskpart.exe' @('/s', $scriptFile)
    if ($r.ExitCode -ne 0) { Write-Host "Partitioning failed (diskpart $($r.ExitCode))."; exit 1 }
    $HostRoot = 'W:\'
    $script:LogDir = 'W:\DMSRecovery\logs'
    New-Item -ItemType Directory -Force -Path $script:LogDir | Out-Null

    Write-Host 'Applying the image...'
    $r = Invoke-Tool 'dism.exe' @('/Apply-Image', "/ImageFile:$image", "/Index:$([int] $kit.image.index)", '/ApplyDir:W:\', "/LogPath:$(Join-Path $script:LogDir 'dism-apply.log')")
    if ($r.ExitCode -ne 0) { Write-Host "DISM /Apply-Image failed ($($r.ExitCode)). Boot the stick again to retry."; exit 1 }

    $cs = Get-CimInstance Win32_ComputerSystem
    $bios = Get-CimInstance Win32_BIOS
    $mac = (Get-CimInstance Win32_NetworkAdapter -Filter 'PhysicalAdapter=True' | Where-Object { $_.MACAddress } | Select-Object -First 1).MACAddress
    $manifestPath = Join-Path $kitDir 'drivers\drivers.json'
    $pack = if (Test-Path -LiteralPath $manifestPath) { Select-KitDriverPack (Get-Content -LiteralPath $manifestPath -Raw | ConvertFrom-Json) $cs.Manufacturer $cs.Model ([string] $cs.SystemSKUNumber) } else { $null }
    if ($pack) {
        $dir = Join-Path $env:TEMP 'dms-drivers'
        Expand-Archive -LiteralPath (Join-Path $kitDir ('drivers\' + $pack.file)) -DestinationPath $dir -Force
        $r = Invoke-Tool 'dism.exe' @('/Image:W:\', '/Add-Driver', "/Driver:$dir", '/Recurse')
        Write-Host "Drivers for $($cs.Manufacturer) $($cs.Model): DISM exit $($r.ExitCode)"
    }

    $counterFile = Join-Path $kitDir 'counter.txt'
    $counter = 1
    if (Test-Path -LiteralPath $counterFile) { [int]::TryParse((Get-Content -LiteralPath $counterFile -Raw).Trim(), [ref] $counter) | Out-Null }
    $name = Get-KitComputerName ([string] $kit.name_pattern) ([string] $bios.SerialNumber) ([string] $mac) $counter
    Set-Content -LiteralPath $counterFile -Value ($counter + 1) -Encoding ASCII
    $password = -join ((48..57) + (65..90) + (97..122) | Get-Random -Count 20 | ForEach-Object { [char] $_ }) + '#9a'
    $encoded = [Convert]::ToBase64String([System.Text.Encoding]::Unicode.GetBytes($password + 'Password'))
    $xml = ([string] $kit.unattend_template).Replace([string] $kit.unattend_name_placeholder, $name).Replace([string] $kit.unattend_password_placeholder, $encoded)
    New-Item -ItemType Directory -Force -Path 'W:\Windows\Panther' | Out-Null
    [System.IO.File]::WriteAllText('W:\Windows\Panther\unattend.xml', $xml, (New-Object System.Text.UTF8Encoding($false)))

    New-Item -ItemType Directory -Force -Path 'W:\DMSRecovery\stage' | Out-Null
    & robocopy.exe (Join-Path $kitDir 'bootstrap') 'W:\DMSRecovery\stage\bootstrap' /E /NFL /NDL /NJH /NJS | Out-Null
    $script:Pending = [pscustomobject]@{ personalize = [pscustomobject]@{ bootstrap = 'stage\bootstrap'; boot_ex = ($kit.winpe.boot_signer -eq 'uefi2023'); bcdboot = $true; marker = [pscustomobject]@{ image_id = $kit.image.image_id; version = [string] $kit.image.version; version_id = $kit.image.version_id; kit_id = $kit.kit_id } } }
    Set-SetupComplete 'W:\'
    Set-ImageMarker 'W:\'

    $bcd = @('W:\Windows', '/s', 'S:', '/f', 'UEFI')
    if ($script:Pending.personalize.boot_ex) { $bcd += '/bootex' }
    $r = Invoke-Tool 'bcdboot.exe' $bcd
    if ($r.ExitCode -ne 0) { Write-Host "bcdboot failed ($($r.ExitCode))."; exit 1 }

    ([ordered]@{ kit_id = $kit.kit_id; computer_name = $name; imaged_at = (Get-Date).ToUniversalTime().ToString('o') } | ConvertTo-Json) | Set-Content -LiteralPath 'W:\DMSRecovery\kit-done.json' -Encoding UTF8
    Write-Host ''
    Write-Host "Done: this PC becomes $name. Remove the USB stick now; restarting in 30 seconds." -ForegroundColor Green
    Start-Sleep -Seconds 30
    Invoke-Tool 'wpeutil.exe' @('reboot') | Out-Null
    exit 0
}

# ---- main ---------------------------------------------------------------------------------------------------------------------------------

if ($NoMain) { return }

if ($KitRoot) { Invoke-BareMetal }

if (-not $HostRoot) {
    foreach ($drive in [System.IO.DriveInfo]::GetDrives()) {
        if ($drive.DriveType -eq 'Fixed' -and $drive.IsReady -and (Test-Path -LiteralPath (Join-Path $drive.Name 'DMSRecovery\pending-op.json'))) { $HostRoot = $drive.Name; break }
    }
}
if (-not $HostRoot) { Write-Host 'DMS recovery: no pending request found.'; exit 0 }

$script:LogDir = Get-RootPath 'logs'
New-Item -ItemType Directory -Force -Path $script:LogDir | Out-Null
try { Start-Transcript -LiteralPath (Join-Path $script:LogDir ("runner-{0}.log" -f (Get-Date -Format 'yyyyMMdd-HHmmss'))) | Out-Null } catch { }

try {
    $script:Pending = Get-Content -LiteralPath (Get-RootPath 'pending-op.json') -Raw | ConvertFrom-Json
} catch { Stop-Run "pending-op.json cannot be read: $($_.Exception.Message)" $true }
if ([string]::IsNullOrWhiteSpace($script:Pending.nonce)) { Stop-Run 'the request has no nonce' $true }
Add-Step 'read_request' $true ("op {0}, image {1}, host {2}, runner {3}" -f $script:Pending.op, $script:Pending.baseline_id, $HostRoot.Substring(0, 2), $script:RunnerVersion)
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
