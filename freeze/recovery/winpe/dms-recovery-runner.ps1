<#
  ============================================================================================================================================
  DMS RECOVERY RUNNER (WinPE side)            *** LAB ONLY. UNVERIFIED. NEVER RUN ON A MACHINE YOU CANNOT RE-INSTALL. ***
  ============================================================================================================================================
  Status : experimental template, written 2026-12-01 for experiments E6 (WinPE ramdisk boots under Secure Boot) and E7 (BitLocker). It has NOT
           been run on any machine. DISM, robocopy and manage-bde behaviour in WinPE is documented in the design, not observed.
  What   : runs inside the customer-built DMS WinPE (started by startnet.cmd after wpeinit). Reads <host>:\DMSRecovery\pending-op.json, and for op
           "reimage" verifies the baseline image hash, unlocks BitLocker if asked to, clears the volume (keeping \DMSRecovery and the keep paths),
           applies the WIM with DISM /Apply-Image, writes <host>:\DMSRecovery\result.json and restarts. For op "boot_once" it only writes a
           result and leaves you at the WinPE command prompt (emergency recovery tools).
  Needs  : the optional components WinPE-WMI, WinPE-NetFX, WinPE-Scripting, WinPE-PowerShell, WinPE-StorageWMI, WinPE-DismCmdlets,
           WinPE-SecureStartup (manage-bde). `dmsfreeze recovery build-winpe` adds them from the ADK you installed. DMS does not ship WinPE.
  Safety : nothing is deleted before (1) the pending request is read and its nonce is present, (2) the baseline file exists directly in
           \DMSRecovery\images and its SHA-256 equals the request's, (3) DISM can read the requested image index, (4) the volume is readable
           (BitLocker unlocked). A failure before step "purge" leaves the volume untouched and restarts into the normal Windows (the one-time boot
           entry is already consumed). A failure AFTER the purge leaves an unbootable volume: result.json says so (ok=false, "interrupted") and
           the baseline image is still in \DMSRecovery\images, so run this runner again from the WinPE command prompt, or re-apply by hand:
               dism /Apply-Image /ImageFile:<host>:\DMSRecovery\images\baseline-<id>.wim /Index:1 /ApplyDir:<host>:\
  Secure Boot: Secure Boot does not validate the contents of boot.wim. The engine verified boot.wim's hash before arming this boot; the runner
           re-verifies the baseline image. See RECOVERY_PROVIDER_DESIGN.md (tamper and security).
#>
$ErrorActionPreference = 'Stop'
$script:Steps = New-Object System.Collections.Generic.List[object]
$script:Started = (Get-Date).ToUniversalTime().ToString('o')
$script:HostRoot = $null
$script:Pending = $null

function Add-Step([string] $name, [bool] $ok, [string] $detail) {
    $script:Steps.Add([ordered]@{ name = $name; ok = $ok; detail = $detail; at = (Get-Date).ToUniversalTime().ToString('o') }) | Out-Null
    Write-Host ("[{0}] {1}: {2}" -f $(if ($ok) { 'ok  ' } else { 'FAIL' }), $name, $detail)
}

function Write-Result([bool] $ok, [string] $message, $imageHashVerified) {
    if ($null -eq $script:HostRoot) { return }
    $result = [ordered]@{
        op                  = if ($script:Pending) { $script:Pending.op } else { 'unknown' }
        nonce               = if ($script:Pending) { $script:Pending.nonce } else { '' }
        ok                  = $ok
        message             = $message
        started_at          = $script:Started
        finished_at         = (Get-Date).ToUniversalTime().ToString('o')
        baseline_id         = if ($script:Pending) { $script:Pending.baseline_id } else { $null }
        image_hash_verified = $imageHashVerified
        steps               = @($script:Steps)
    }
    $json = $result | ConvertTo-Json -Depth 6
    [System.IO.File]::WriteAllText((Join-Path $script:HostRoot 'DMSRecovery\result.json'), $json, (New-Object System.Text.UTF8Encoding($false)))
}

function Stop-Run([string] $message, [bool] $reboot) {
    Add-Step 'stop' $false $message
    Write-Result $false $message $null
    if ($reboot) { Start-Sleep -Seconds 5; wpeutil reboot }
    exit 1
}

# 1. find the host volume: the drive that holds \DMSRecovery\pending-op.json (drive letters in WinPE differ from Windows).
foreach ($drive in [System.IO.DriveInfo]::GetDrives()) {
    if ($drive.DriveType -ne 'Fixed' -or -not $drive.IsReady) { continue }
    if (Test-Path -LiteralPath (Join-Path $drive.Name 'DMSRecovery\pending-op.json')) { $script:HostRoot = $drive.Name; break }
}
if ($null -eq $script:HostRoot) {
    Write-Host 'DMS recovery: no pending request found on any fixed drive (BitLocker locked? run  manage-bde -status ). Leaving you at the command prompt.'
    exit 0
}
$hostDrive = $script:HostRoot.Substring(0, 2)
try {
    $script:Pending = Get-Content -LiteralPath (Join-Path $script:HostRoot 'DMSRecovery\pending-op.json') -Raw | ConvertFrom-Json
} catch { Stop-Run "pending-op.json cannot be read: $($_.Exception.Message)" $false }
if ([string]::IsNullOrWhiteSpace($script:Pending.nonce)) { Stop-Run 'the request has no nonce' $false }
Add-Step 'read_request' $true ("op {0}, baseline {1}, host {2}" -f $script:Pending.op, $script:Pending.baseline_id, $hostDrive)
Write-Result $false 'running' $null   # a power loss from here on is visible as ok=false "running"

# 2. boot_once = emergency shell: no image is applied.
if ($script:Pending.op -eq 'boot_once') {
    Add-Step 'shell' $true 'emergency recovery shell; nothing is changed. Tools: diskpart, bcdedit, dism, manage-bde, powershell. Restart with: wpeutil reboot'
    Write-Result $true 'boot_once shell started' $null
    exit 0
}
if ($script:Pending.op -ne 'reimage') { Stop-Run "unknown op '$($script:Pending.op)'" $false }

# 3. validate the request before anything is touched
$file = [string] $script:Pending.baseline_file
if ($file -notmatch '^baseline-[A-Za-z0-9_-]{1,40}\.wim$') { Stop-Run "invalid baseline file name '$file'" $true }
$image = Join-Path $script:HostRoot ("DMSRecovery\images\" + $file)
if (-not (Test-Path -LiteralPath $image)) { Stop-Run "baseline image not found: $image" $true }
$index = [int] $script:Pending.image_index
if ($index -lt 1) { Stop-Run 'invalid image index' $true }

Write-Host 'Verifying the baseline image hash (this reads the whole file)...'
$actual = (Get-FileHash -LiteralPath $image -Algorithm SHA256).Hash.ToLowerInvariant()
if ($actual -ne ([string] $script:Pending.baseline_sha256).ToLowerInvariant()) {
    Stop-Run "baseline image hash mismatch (file $actual): the image was changed. Nothing was touched." $true
}
Add-Step 'verify_image' $true "SHA-256 $actual"

& dism.exe /Get-WimInfo "/WimFile:$image" "/Index:$index" | Out-Null
if ($LASTEXITCODE -ne 0) { Stop-Run "DISM cannot read image index $index (exit $LASTEXITCODE)" $true }
Add-Step 'wim_info' $true "image index $index readable"

# 4. BitLocker: the volume must be readable. 'suspend' = the engine suspended the protectors for one reboot (clear key); 'recovery_key' = ask.
$status = (& manage-bde.exe -status $hostDrive 2>&1 | Out-String)
$locked = $status -match 'Lock Status:\s+Locked'
if ($locked) {
    if ($script:Pending.bitlocker.unlock -eq 'recovery_key') {
        $key = Read-Host 'BitLocker recovery password (48 digits, with dashes)'
        & manage-bde.exe -unlock $hostDrive -RecoveryPassword $key | Out-Null
        if ($LASTEXITCODE -ne 0) { Stop-Run 'BitLocker unlock failed. Nothing was touched.' $true }
        Add-Step 'bitlocker_unlock' $true 'unlocked with the recovery password'
    } else {
        Stop-Run 'the volume is still locked although the protectors should be suspended. Nothing was touched; use the attended recovery_key mode.' $true
    }
} else {
    Add-Step 'bitlocker_unlock' $true 'volume readable (BitLocker off, suspended or unlocked)'
}

# 5. purge: delete everything on the volume except \DMSRecovery, the keep paths and system folders. THIS IS THE POINT OF NO RETURN.
if (-not (Test-Path -LiteralPath (Join-Path $script:HostRoot 'DMSRecovery\images'))) { Stop-Run 'recovery folder vanished' $true }
$empty = Join-Path $env:TEMP 'dms-empty'
New-Item -ItemType Directory -Force -Path $empty | Out-Null
$keepDirs = @('System Volume Information', '$RECYCLE.BIN')
foreach ($k in @($script:Pending.keep_paths)) { if ($k) { $keepDirs += (Join-Path $script:HostRoot $k) } }
$roboArgs = @($empty, $script:HostRoot, '/MIR', '/B', '/R:0', '/W:0', '/NFL', '/NDL', '/NJH', '/NJS', '/XD') + $keepDirs + @('/XF', 'pagefile.sys', 'hiberfil.sys', 'swapfile.sys')
Write-Result $false 'interrupted: purge started, the baseline has not been applied yet' $true
& robocopy.exe @roboArgs | Out-Null
if ($LASTEXITCODE -ge 8) { Stop-Run "purge failed (robocopy exit $LASTEXITCODE). The volume may be partly cleared: re-run the runner or apply the image by hand (see the header)." $false }
Add-Step 'purge' $true "robocopy exit $LASTEXITCODE; kept: $($keepDirs -join ', ')"

# 6. apply
& dism.exe /Apply-Image "/ImageFile:$image" "/Index:$index" "/ApplyDir:$($script:HostRoot)" /Verify
if ($LASTEXITCODE -ne 0) { Stop-Run "DISM /Apply-Image failed (exit $LASTEXITCODE). The volume is NOT bootable: re-run the runner or apply by hand (see the header)." $false }
Add-Step 'apply_image' $true "applied index $index"

# 7. BitLocker: keep the first Windows boot from asking for the key (the engine resumes protection afterwards).
if ($script:Pending.bitlocker.state -ne 'off' -and $script:Pending.bitlocker.suspended) {
    & manage-bde.exe -protectors -disable $hostDrive -RebootCount 1 | Out-Null
    Add-Step 'bitlocker_suspend_again' ($LASTEXITCODE -eq 0) "manage-bde exit $LASTEXITCODE"
}

Write-Result $true 'baseline applied' $true
Write-Host 'DMS recovery finished. Restarting into Windows...'
Start-Sleep -Seconds 5
wpeutil reboot
