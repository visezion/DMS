<#
.SYNOPSIS
    Phase 5 lab test: freezes ONE secondary volume of a disposable test VM with the RAM overlay and proves that it comes back unchanged
    after a restart.

.DESCRIPTION
    Development VM only, after Install-TestFilter.ps1 has put DmsFreezeFlt on the volume (same guards: Assert-DmsfzTestVm, secondary
    volume). Run the stages in order; the ones marked (restart) need a VM restart before the next stage:

      Prepare          writes a 4 MiB baseline file with random data to the volume and records its SHA-256 on C: (C: is never protected)
      Freeze           writes the overlay size to Parameters\Volumes\<instance id> and restarts the volume device; checks the driver reports
                       the volume as protected (DMSFZ_VOLUME_PROTECTED)
      Write            overwrites the first MiB of the baseline, creates a session file, reads both back through the overlay, and checks
                       that the driver counted the redirected writes                                                     (restart)
      VerifyRestored   checks the baseline hash is the original one, the session file is gone and the volume is protected again
      Thaw             removes the configuration value and restarts the volume device; checks the volume passes through, then writes a
                       file that must survive                                                                            (restart)
      VerifyThawed     checks that file survived (the volume is no longer frozen)
      Status           prints the driver status and every filtered volume (GET_STATUS, GET_VOLUMES)

    Every stage appends its result to C:\ProgramData\DmsFreezeFltTest\overlay-test.json, the evidence for docs/TEST_RESULTS.md.

.EXAMPLE
    $env:DMS_FREEZE_VM_TESTS = '1'; .\Test-RamOverlay.ps1 -Volume E: -Stage Prepare
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory)] [string] $Volume,
    [Parameter(Mandatory)] [ValidateSet('Prepare', 'Freeze', 'Write', 'VerifyRestored', 'Thaw', 'VerifyThawed', 'Status')] [string] $Stage,
    [ValidateRange(16, 16384)] [int] $OverlayMb = 256
)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'DmsFreezeFltTestVm.ps1')

# CTL_CODE(0x8F5A, 0x801, METHOD_BUFFERED, FILE_READ_ACCESS) and the layout of DMSFZ_VOLUME_LIST, see include\DmsFreezeFltIoctl.h.
$script:DmsfzIoctlGetVolumes = [Convert]::ToUInt32('8F5A6004', 16)
$script:DmsfzVolumeEntrySize = 512  # protocol 3: the entry grew from 464 bytes, the fields read here keep their offsets
$script:DmsfzVolumeListSize = 8 + 16 * $script:DmsfzVolumeEntrySize
$script:DmsfzVolumesKey = 'HKLM:\SYSTEM\CurrentControlSet\Services\DmsFreezeFlt\Parameters\Volumes'
$script:EvidenceFile = Join-Path $script:DmsfzStateDir 'overlay-test.json'
$stateNames = @{ 0 = 'pass_through'; 1 = 'protected'; 2 = 'protection_failed' }
$levelNames = @{ 0 = 'normal'; 1 = 'warning'; 2 = 'critical'; 3 = 'exhausted' }

function Get-DmsfzVolumes {
    $handle = [Dmsfz.Native]::CreateFile('\\.\DmsFreezeFlt', $script:DmsfzGenericRead, 3, [IntPtr]::Zero, 3, 0, [IntPtr]::Zero)
    if ($handle.IsInvalid) {
        throw "cannot open \\.\DmsFreezeFlt (Win32 error $([Runtime.InteropServices.Marshal]::GetLastWin32Error())): no volume is filtered"
    }
    try {
        $buffer = New-Object byte[] $script:DmsfzVolumeListSize
        $returned = [uint32]0
        if (-not [Dmsfz.Native]::DeviceIoControl($handle, $script:DmsfzIoctlGetVolumes, [IntPtr]::Zero, 0, $buffer, $buffer.Length, [ref] $returned, [IntPtr]::Zero)) {
            throw "IOCTL_DMSFZ_GET_VOLUMES failed (Win32 error $([Runtime.InteropServices.Marshal]::GetLastWin32Error()))"
        }
        $structSize = [BitConverter]::ToUInt32($buffer, 0)
        if ($structSize -ne $script:DmsfzVolumeListSize) {
            throw "DMSFZ_VOLUME_LIST is $structSize bytes, this script expects $($script:DmsfzVolumeListSize): protocol mismatch"
        }
        $count = [BitConverter]::ToUInt32($buffer, 4)
        for ($i = 0; $i -lt $count; $i++) {
            $o = 8 + $i * $script:DmsfzVolumeEntrySize
            [pscustomobject]@{
                InstanceId = [Text.Encoding]::Unicode.GetString($buffer, $o, 400).TrimEnd([char]0)
                State = $stateNames[[int][BitConverter]::ToUInt32($buffer, $o + 400)]
                Level = $levelNames[[int][BitConverter]::ToUInt32($buffer, $o + 404)]
                LastError = '0x{0:X8}' -f [BitConverter]::ToInt32($buffer, $o + 408)
                SectorSize = [BitConverter]::ToUInt32($buffer, $o + 412)
                VolumeBytes = [BitConverter]::ToUInt64($buffer, $o + 416)
                OverlayMaxBytes = [BitConverter]::ToUInt64($buffer, $o + 424)
                OverlayUsedBytes = [BitConverter]::ToUInt64($buffer, $o + 432)
                WritesRedirected = [BitConverter]::ToUInt64($buffer, $o + 440)
                WritesFailed = [BitConverter]::ToUInt64($buffer, $o + 448)
                ReadsServed = [BitConverter]::ToUInt64($buffer, $o + 456)
            }
        }
    } finally {
        $handle.Dispose()
    }
}

function Get-VolumeEntry([string] $instanceId) {
    $entry = @(Get-DmsfzVolumes) | Where-Object { $_.InstanceId -eq $instanceId } | Select-Object -First 1
    if (-not $entry) {
        throw "The driver does not list ${instanceId}: the filter is not attached to this volume."
    }
    return $entry
}

function Expand-Evidence($items) {
    # Windows PowerShell 5.1 ConvertFrom-Json returns a JSON array as one object; unroll (also older, nested files).
    # It also writes an array wrapped in a PSObject as { "value": [...], "Count": n }.
    foreach ($item in $items) {
        if ($item -is [array]) { Expand-Evidence $item }
        elseif ($item.PSObject.Properties['value'] -and -not $item.PSObject.Properties['stage']) { Expand-Evidence $item.value }
        else { $item }
    }
}

function Read-Evidence {
    if (Test-Path $script:EvidenceFile) {
        return @(Expand-Evidence (Get-Content $script:EvidenceFile -Raw | ConvertFrom-Json))
    }
    return @()
}

function Add-Evidence([string] $stage, [bool] $passed, $details) {
    $all = @(Read-Evidence) + [pscustomobject]@{
        stage = $stage; passed = $passed; at = (Get-Date).ToString('o'); boot = (Get-CimInstance Win32_OperatingSystem).LastBootUpTime.ToString('o')
        details = $details
    }
    New-Item -ItemType Directory -Force $script:DmsfzStateDir | Out-Null
    # One entry at a time: ConvertTo-Json on the whole array can produce the { "value": ... } wrapper.
    '[' + (($all | ForEach-Object { ConvertTo-Json -InputObject $_ -Depth 6 }) -join ",`n") + ']' |
        Set-Content -Path $script:EvidenceFile -Encoding UTF8
    Write-Host ("{0}: {1}" -f $stage, $(if ($passed) { 'PASS' } else { 'FAIL' }))
    $details | Format-List | Out-String | Write-Host
    if (-not $passed) {
        exit 1
    }
}

function Get-RecordedHash {
    $prepare = @(Read-Evidence) | Where-Object { $_.stage -eq 'Prepare' -and $_.passed } | Select-Object -Last 1
    if (-not $prepare) {
        throw 'Run the Prepare stage first.'
    }
    return $prepare.details.baseline_sha256
}

Assert-DmsfzTestVm
$device = Get-DmsfzVolumeDevice $Volume
Assert-DmsfzSecondaryVolume $device.Letter
$root = "$($device.Letter)\"
$baseline = Join-Path $root 'dmsfz-baseline.bin'
$sessionFile = Join-Path $root 'dmsfz-session-write.txt'
$thawFile = Join-Path $root 'dmsfz-thawed-write.txt'

switch ($Stage) {
    'Status' {
        Get-DmsfzDriverStatus | Format-List | Out-String | Write-Host
        Get-DmsfzVolumes | Format-List | Out-String | Write-Host
    }

    'Prepare' {
        $bytes = New-Object byte[] (4MB)
        [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
        [IO.File]::WriteAllBytes($baseline, $bytes)
        Remove-Item $sessionFile, $thawFile -ErrorAction SilentlyContinue
        Write-VolumeCache -DriveLetter $device.Letter.TrimEnd(':')
        $hash = (Get-FileHash $baseline -Algorithm SHA256).Hash
        Add-Evidence 'Prepare' $true ([pscustomobject]@{ volume = $device.Letter; instance_id = $device.InstanceId; baseline_sha256 = $hash })
    }

    'Freeze' {
        New-Item -Path $script:DmsfzVolumesKey -Force | Out-Null
        New-ItemProperty -Path $script:DmsfzVolumesKey -Name $device.InstanceId -PropertyType DWord -Value $OverlayMb -Force | Out-Null
        if (-not (Restart-DmsfzDevice $device.InstanceId)) {
            Write-Host 'Restart the VM, then run the stage Status to confirm the volume is protected before the Write stage.'
            return
        }
        $entry = Get-VolumeEntry $device.InstanceId
        Add-Evidence 'Freeze' ($entry.State -eq 'protected') $entry
    }

    'Write' {
        $before = Get-VolumeEntry $device.InstanceId
        if ($before.State -ne 'protected') {
            Add-Evidence 'Write' $false ([pscustomobject]@{ reason = "volume is $($before.State), not protected"; entry = $before })
        }
        $original = Get-RecordedHash
        $stream = [IO.File]::Open($baseline, 'Open', 'ReadWrite', 'None')
        try {
            $junk = New-Object byte[] (1MB)
            for ($i = 0; $i -lt $junk.Length; $i++) { $junk[$i] = 0x5A }
            $stream.Write($junk, 0, $junk.Length)
            $stream.Flush($true)
        } finally {
            $stream.Dispose()
        }
        Set-Content -Path $sessionFile -Value "written in the frozen session at $((Get-Date).ToString('o'))" -Encoding UTF8
        Write-VolumeCache -DriveLetter $device.Letter.TrimEnd(':')
        $after = Get-VolumeEntry $device.InstanceId
        $modifiedHash = (Get-FileHash $baseline -Algorithm SHA256).Hash
        $passed = ($modifiedHash -ne $original) -and (Test-Path $sessionFile) -and ($after.WritesRedirected -gt $before.WritesRedirected) -and
            ($after.OverlayUsedBytes -gt 0) -and ($after.WritesFailed -eq $before.WritesFailed)
        Add-Evidence 'Write' $passed ([pscustomobject]@{
            baseline_changed_in_session = ($modifiedHash -ne $original); session_file_visible = (Test-Path $sessionFile)
            writes_redirected = "$($before.WritesRedirected) -> $($after.WritesRedirected)"; overlay_used_bytes = $after.OverlayUsedBytes
            writes_failed = $after.WritesFailed; reads_served = $after.ReadsServed; level = $after.Level
        })
        Write-Host 'Now restart the VM, then run the stage VerifyRestored.'
    }

    'VerifyRestored' {
        $original = Get-RecordedHash
        $entry = Get-VolumeEntry $device.InstanceId
        $hash = (Get-FileHash $baseline -Algorithm SHA256).Hash
        $passed = ($hash -eq $original) -and -not (Test-Path $sessionFile) -and ($entry.State -eq 'protected')
        Add-Evidence 'VerifyRestored' $passed ([pscustomobject]@{
            baseline_sha256 = $hash; matches_original = ($hash -eq $original); session_file_present = (Test-Path $sessionFile)
            state = $entry.State; writes_redirected_since_boot = $entry.WritesRedirected; overlay_used_bytes = $entry.OverlayUsedBytes
        })
    }

    'Thaw' {
        Remove-ItemProperty -Path $script:DmsfzVolumesKey -Name $device.InstanceId -ErrorAction SilentlyContinue
        if (-not (Restart-DmsfzDevice $device.InstanceId)) {
            Write-Host 'Restart the VM, then run the stage Thaw again.'
            return
        }
        $entry = Get-VolumeEntry $device.InstanceId
        if ($entry.State -eq 'pass_through') {
            Set-Content -Path $thawFile -Value "written in a thawed session at $((Get-Date).ToString('o'))" -Encoding UTF8
            Write-VolumeCache -DriveLetter $device.Letter.TrimEnd(':')
        }
        Add-Evidence 'Thaw' ($entry.State -eq 'pass_through' -and (Test-Path $thawFile)) $entry
        Write-Host 'Now restart the VM, then run the stage VerifyThawed.'
    }

    'VerifyThawed' {
        $entry = Get-VolumeEntry $device.InstanceId
        $passed = (Test-Path $thawFile) -and ($entry.State -eq 'pass_through')
        Add-Evidence 'VerifyThawed' $passed ([pscustomobject]@{ thawed_file_survived = (Test-Path $thawFile); state = $entry.State })
    }
}
