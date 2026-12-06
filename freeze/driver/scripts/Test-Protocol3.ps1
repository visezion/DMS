<#
.SYNOPSIS
    Phase 6 lab test (driver protocol 3): layout, pass-through extents, control block, RAM and disk overlay, exhaustion on ONE secondary
    volume of a disposable test VM.

.DESCRIPTION
    Development VM only, after Install-TestFilter.ps1 has put DmsFreezeFlt on the volume (same guards as every lab script:
    Assert-DmsfzTestVm = elevated, VM, marker file C:\DMS-FREEZE-TEST-VM.txt, DMS_FREEZE_VM_TESTS=1; secondary volume only).
    The script builds the persistent area itself: <volume>\DMSFreeze\control.bin (1 MiB), overlay.bin (disk overlay only), pass.bin (a
    pass-through test file), reads their extents with FSCTL_GET_RETRIEVAL_POINTERS, writes the layout blob (CRC32C) to
    HKLM\...\DmsFreezeFlt\Parameters\Layout\<instance id> and the first control record in control.bin. The driver reads all of that when
    the volume starts. Stages that say (restart) need a RESTART OF THE VM before the next stage (a volume that owns a control block
    refuses to be stopped, so restarting its device with pnputil also needs a VM restart after the first time).

    Order (the coordinator's procedure is in freeze/driver/BUILD.md, section "Lab procedure, protocol 3"):

      Status                                    prints the driver status and the volume entries
      Prepare -OverlayType Ram|Disk [-OverlayMb]  thawed only: creates DMSFreeze\ files, baseline files, layout and control record
      Freeze [-NoRestart]                       restarts the volume device (or checks, with -NoRestart after a VM restart): must be frozen
      Write                                     changes a normal file (must be restored) and the pass-through file (must persist)   (restart)
      VerifyRestored                            normal file restored, pass-through change persisted, new generation, frozen again
      SetNextThawed                             SET_NEXT_STATE thawed while frozen; this session stays frozen                      (restart)
      VerifyThawed                              the session is thawed; writes a marker and changes the baseline file               (restart)
      VerifyThawedPersisted                     the thawed session's changes persisted, still thawed (mode thawed)
      SetNextFrozen                             SET_NEXT_STATE frozen                                                              (restart)
      VerifyFrozenAgain                         frozen again, the thawed session's changes are the new baseline
      ThawRestarts [-Count 2]                   SET_NEXT_STATE "thawed for N restarts"                                             (restart)
      CountdownCheck                            run after each restart: restart 1..N thawed (counting), restart N+1 frozen (restart, N times)
      Exhaustion                                small overlay: writes until the overlay is full; must fail, system must stay stable (restart)
      VerifyExhaustionRestored                  the baseline is intact, the big file is gone, frozen again
      Cleanup                                   thawed next boot, removes the layout value                                         (restart)
      CleanupFiles                              after that restart: deletes DMSFreeze\ and the test files

    Every stage appends its result to C:\ProgramData\DmsFreezeFltTest\protocol3-test.json (the evidence for docs/TEST_RESULTS.md).
    Restoring the VM snapshot is always an acceptable way to recover.

.EXAMPLE
    $env:DMS_FREEZE_VM_TESTS = '1'; .\Test-Protocol3.ps1 -Volume E: -Stage Prepare -OverlayType Disk -OverlayMb 256
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory)] [string] $Volume,
    [Parameter(Mandatory)] [ValidateSet('Status', 'Prepare', 'Freeze', 'Write', 'VerifyRestored', 'SetNextThawed', 'VerifyThawed', 'VerifyThawedPersisted',
        'SetNextFrozen', 'VerifyFrozenAgain', 'ThawRestarts', 'CountdownCheck', 'Exhaustion', 'VerifyExhaustionRestored', 'Cleanup', 'CleanupFiles')]
    [string] $Stage,
    [ValidateSet('Ram', 'Disk')] [string] $OverlayType = 'Ram',
    [ValidateRange(16, 16384)] [int] $OverlayMb = 64,
    [ValidateRange(1, 50)] [int] $Count = 2,
    [switch] $NoRestart
)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'DmsFreezeFltTestVm.ps1')
. (Join-Path $PSScriptRoot 'DmsFreezeFltProtocol3.ps1')

Assert-DmsfzTestVm
$device = Get-DmsfzVolumeDevice $Volume
Assert-DmsfzSecondaryVolume $device.Letter
$letter = $device.Letter.TrimEnd(':')
$root = "$($device.Letter)\"
$area = Join-Path $root 'DMSFreeze'
$baseline = Join-Path $root 'dmsfz-baseline.bin'
$sessionFile = Join-Path $root 'dmsfz-session-write.txt'
$thawedMarker = Join-Path $root 'dmsfz-thawed-marker.txt'
$exhaustFile = Join-Path $root 'dmsfz-exhaust.bin'
$passFile = Join-Path $area 'pass.bin'
$currentBoot = (Get-CimInstance Win32_OperatingSystem).LastBootUpTime.ToString('o')

function Get-Hash([string] $path) { (Get-FileHash $path -Algorithm SHA256).Hash }

function Test-Entry([string] $instanceId) {
    try { return Get-VolumeEntry $instanceId } catch { return $null }
}

function Get-RecordedBaselineHash {
    $item = @(Read-Evidence) | Where-Object { $_.passed -and $_.details.PSObject.Properties['baseline_sha256'] } | Select-Object -Last 1
    if (-not $item) { throw 'Run the Prepare stage first.' }
    return $item.details.baseline_sha256
}

function Get-PrepareInThisBoot {
    $prepare = @(Read-Evidence) | Where-Object { $_.stage -eq 'Prepare' -and $_.passed } | Select-Object -Last 1
    return ($prepare -and $prepare.boot -eq $currentBoot)
}

# The driver reads the layout once, when the volume starts. After Prepare in THIS boot session it still holds the previous layout, whose control extent
# may now be free space that was reused: writing the control block (SET_NEXT_STATE) before the restart could damage another file.
function Assert-LayoutIsActive {
    if (Get-PrepareInThisBoot) {
        throw 'Prepare ran in this boot session: restart the VM first (the driver still holds the previous layout until the volume starts again).'
    }
}

function Assert-OtherBoot([string] $stageName) {
    $previous = Get-LastEvidence $stageName
    if ($previous.boot -eq $currentBoot) {
        throw "The stage $stageName ran in this boot session: restart the VM first."
    }
    return $previous
}

switch ($Stage) {
    'Status' {
        Get-DmsfzDriverStatus | Format-List | Out-String | Write-Host
        @(Get-VolumeEntries) | ForEach-Object { $_ | Format-List | Out-String | Write-Host }
    }

    'Prepare' {
        $entry = Test-Entry $device.InstanceId
        if ($entry -and $entry.State -eq 'protected') {
            throw "$($device.Letter) is frozen in this session: the layout and the DMSFreeze files may only be created while it is thawed (a frozen session's allocations are reverted). Run SetNextThawed, restart, then Prepare."
        }
        $sizes = Get-ClusterSize $letter
        if (Test-Path $area) {
            & attrib.exe -h -s $area | Out-Null
            Remove-Item -Recurse -Force $area
        }
        New-Item -ItemType Directory -Force $area | Out-Null
        & attrib.exe +h +s $area | Out-Null

        # control.bin: 1 MiB, the first 4 KiB is slot A (sequence 1, mode frozen); overlay.bin: the disk overlay budget; pass.bin: random data.
        New-FullFile (Join-Path $area 'control.bin') 1MB (New-ControlSlot 1)
        $overlayFile = Join-Path $area 'overlay.bin'
        if ($OverlayType -eq 'Disk') {
            New-FullFile $overlayFile ([long]$OverlayMb * 1MB) $null
        }
        New-FullFile $passFile 4MB $null -Random
        New-FullFile $baseline 4MB $null -Random
        Remove-Item $sessionFile, $thawedMarker, $exhaustFile -ErrorAction SilentlyContinue
        Write-VolumeCache -DriveLetter $letter

        $extents = @()
        foreach ($e in @(Get-FileExtents (Join-Path $area 'control.bin') $sizes.Cluster)) { $extents += [pscustomobject]@{ offset = $e.offset; length = $e.length; kind = 1 } }
        if ($OverlayType -eq 'Disk') {
            foreach ($e in @(Get-FileExtents $overlayFile $sizes.Cluster)) { $extents += [pscustomobject]@{ offset = $e.offset; length = $e.length; kind = 2 } }
        }
        foreach ($e in @(Get-FileExtents $passFile $sizes.Cluster)) { $extents += [pscustomobject]@{ offset = $e.offset; length = $e.length; kind = 4 } }
        $controlExtents = @($extents | Where-Object { $_.kind -eq 1 })
        if ($controlExtents.Count -ne 1) {
            throw "control.bin has $($controlExtents.Count) extents; the layout allows exactly one control extent. Free space on the volume is fragmented: use a fresh volume."
        }

        $typeCode = if ($OverlayType -eq 'Disk') { 2 } else { 1 }
        $flags = if ($OverlayType -eq 'Disk') { 2 } else { 0 }
        $blob = New-LayoutBlob $typeCode $OverlayMb $flags $sizes.Sector $extents
        New-Item -Path $script:DmsfzLayoutKey -Force | Out-Null
        Remove-ItemProperty -Path $script:DmsfzVolumesKey -Name $device.InstanceId -ErrorAction SilentlyContinue
        New-ItemProperty -Path $script:DmsfzLayoutKey -Name $device.InstanceId -PropertyType Binary -Value $blob -Force | Out-Null

        Add-Evidence 'Prepare' $true ([pscustomobject]@{
            volume = $device.Letter; instance_id = $device.InstanceId; overlay_type = $OverlayType.ToLowerInvariant(); overlay_mb = $OverlayMb
            sector_size = $sizes.Sector; cluster_size = $sizes.Cluster; layout_bytes = $blob.Length
            extents = @($extents | ForEach-Object { '{0}:0x{1:X}+0x{2:X}' -f $_.kind, $_.offset, $_.length })
            baseline_sha256 = (Get-Hash $baseline); pass_sha256_original = (Get-Hash $passFile)
        })
        Write-Host 'Now run the stage Freeze (it restarts the volume device; if that needs a VM restart, restart and use Freeze -NoRestart).'
    }

    'Freeze' {
        $prepare = Get-LastEvidence 'Prepare'
        $caps = Get-DmsfzDriverStatus
        if (-not $NoRestart) {
            if (-not (Restart-DmsfzDevice $device.InstanceId)) {
                Write-Host 'Restart the VM, then run Freeze -NoRestart.'
                return
            }
        }
        $entry = Get-VolumeEntry $device.InstanceId
        $encryptedOk = if ($prepare.details.overlay_type -eq 'disk') { $entry.OverlayEncrypted } else { -not $entry.OverlayEncrypted }
        $passed = ($caps.ProtocolVersion -eq 3) -and ($entry.State -eq 'protected') -and ($entry.OverlayType -eq $prepare.details.overlay_type) -and
            ($entry.SessionMode -eq 'frozen') -and ($entry.NextMode -eq 'frozen') -and ($entry.ControlStatus -eq 'ok') -and $entry.LayoutPresent -and
            (-not $entry.LayoutInvalid) -and (-not $entry.ControlFailSafe) -and ($entry.PassThroughBytes -gt 0) -and ($entry.Generation -ge 1) -and $encryptedOk
        Add-Evidence 'Freeze' $passed ([pscustomobject]@{ protocol_version = $caps.ProtocolVersion; entry = $entry })
    }

    'Write' {
        $before = Get-VolumeEntry $device.InstanceId
        if ($before.State -ne 'protected') {
            Add-Evidence 'Write' $false ([pscustomobject]@{ reason = "volume is $($before.State), not protected"; entry = $before })
        }
        $prepare = Get-LastEvidence 'Prepare'
        $originalBaseline = Get-RecordedBaselineHash
        foreach ($target in @(@{ Path = $baseline; Fill = 0x5A }, @{ Path = $passFile; Fill = 0xC3 })) {
            $stream = [IO.File]::Open($target.Path, 'Open', 'ReadWrite', 'None')
            try {
                $junk = New-Object byte[] (1MB)
                for ($i = 0; $i -lt $junk.Length; $i++) { $junk[$i] = $target.Fill }
                $stream.Write($junk, 0, $junk.Length)
                $stream.Flush($true)
            } finally {
                $stream.Dispose()
            }
        }
        Set-Content -Path $sessionFile -Value "written in the frozen session at $((Get-Date).ToString('o'))" -Encoding UTF8
        Write-VolumeCache -DriveLetter $letter
        $after = Get-VolumeEntry $device.InstanceId
        $baselineNow = Get-Hash $baseline
        $passNow = Get-Hash $passFile
        $passed = ($baselineNow -ne $originalBaseline) -and ($passNow -ne $prepare.details.pass_sha256_original) -and (Test-Path $sessionFile) -and
            ($after.WritesRedirected -gt $before.WritesRedirected) -and ($after.PassThroughWrites -gt $before.PassThroughWrites) -and
            ($after.OverlayUsedBytes -gt 0) -and ($after.WritesFailed -eq $before.WritesFailed)
        Add-Evidence 'Write' $passed ([pscustomobject]@{
            baseline_changed_in_session = ($baselineNow -ne $originalBaseline); pass_through_file_changed = ($passNow -ne $prepare.details.pass_sha256_original)
            pass_sha256_modified = $passNow; session_file_visible = (Test-Path $sessionFile)
            writes_redirected = "$($before.WritesRedirected) -> $($after.WritesRedirected)"; pass_through_writes = "$($before.PassThroughWrites) -> $($after.PassThroughWrites)"
            overlay_used_bytes = $after.OverlayUsedBytes; writes_failed = $after.WritesFailed; reads_served = $after.ReadsServed; level = $after.Level
        })
        Write-Host 'Now restart the VM, then run the stage VerifyRestored.'
    }

    'VerifyRestored' {
        $write = Assert-OtherBoot 'Write'
        $freeze = Get-LastEvidence 'Freeze'
        $entry = Get-VolumeEntry $device.InstanceId
        $prepare = Get-LastEvidence 'Prepare'
        $baselineNow = Get-Hash $baseline
        $passNow = Get-Hash $passFile
        $passed = ($baselineNow -eq (Get-RecordedBaselineHash)) -and (-not (Test-Path $sessionFile)) -and ($passNow -eq $write.details.pass_sha256_modified) -and
            ($passNow -ne $prepare.details.pass_sha256_original) -and ($entry.State -eq 'protected') -and ($entry.SessionMode -eq 'frozen') -and
            ($entry.Generation -gt $freeze.details.entry.Generation) -and ($entry.ControlStatus -eq 'ok')
        Add-Evidence 'VerifyRestored' $passed ([pscustomobject]@{
            baseline_restored = ($baselineNow -eq (Get-RecordedBaselineHash)); session_file_present = (Test-Path $sessionFile)
            pass_through_change_persisted = ($passNow -eq $write.details.pass_sha256_modified)
            generation = "$($freeze.details.entry.Generation) -> $($entry.Generation)"; entry = $entry
        })
    }

    'SetNextThawed' {
        Assert-LayoutIsActive
        $entry = Get-VolumeEntry $device.InstanceId
        $answer = Set-NextState $device.InstanceId 2
        $passed = ($entry.State -eq 'protected') -and ($answer.NextMode -eq 'thawed') -and ($answer.SessionMode -eq 'frozen') -and ($answer.State -eq 'protected')
        Add-Evidence 'SetNextThawed' $passed ([pscustomobject]@{ before = $entry; read_back = $answer })
        Write-Host 'This session stays frozen. Restart the VM, then run the stage VerifyThawed.'
    }

    'VerifyThawed' {
        Assert-OtherBoot 'SetNextThawed' | Out-Null
        $entry = Get-VolumeEntry $device.InstanceId
        $passed = ($entry.State -eq 'pass_through') -and ($entry.SessionMode -eq 'thawed') -and ($entry.NextMode -eq 'thawed') -and $entry.LayoutPresent
        $details = [ordered]@{ entry = $entry }
        if ($passed) {
            Set-Content -Path $thawedMarker -Value "written in a thawed session at $((Get-Date).ToString('o'))" -Encoding UTF8
            $stream = [IO.File]::Open($baseline, 'Open', 'ReadWrite', 'None')
            try {
                $junk = New-Object byte[] (64KB)
                for ($i = 0; $i -lt $junk.Length; $i++) { $junk[$i] = 0x77 }
                $stream.Write($junk, 0, $junk.Length)
                $stream.Flush($true)
            } finally {
                $stream.Dispose()
            }
            Write-VolumeCache -DriveLetter $letter
            $details['baseline_sha256'] = Get-Hash $baseline
            $details['pass_through_writes'] = $entry.PassThroughWrites
        }
        Add-Evidence 'VerifyThawed' $passed ([pscustomobject]$details)
        Write-Host 'Now restart the VM, then run the stage VerifyThawedPersisted.'
    }

    'VerifyThawedPersisted' {
        $thawed = Assert-OtherBoot 'VerifyThawed'
        $entry = Get-VolumeEntry $device.InstanceId
        $passed = (Test-Path $thawedMarker) -and ((Get-Hash $baseline) -eq $thawed.details.baseline_sha256) -and ($entry.State -eq 'pass_through') -and
            ($entry.SessionMode -eq 'thawed') -and ($entry.NextMode -eq 'thawed') -and ($entry.Generation -gt $thawed.details.entry.Generation)
        Add-Evidence 'VerifyThawedPersisted' $passed ([pscustomobject]@{ marker_survived = (Test-Path $thawedMarker); entry = $entry })
    }

    'SetNextFrozen' {
        Assert-LayoutIsActive
        $entry = Get-VolumeEntry $device.InstanceId
        $answer = Set-NextState $device.InstanceId 1
        $passed = ($answer.NextMode -eq 'frozen') -and ($answer.SessionMode -eq $entry.SessionMode)
        Add-Evidence 'SetNextFrozen' $passed ([pscustomobject]@{ before = $entry; read_back = $answer })
        Write-Host 'Restart the VM, then run the stage VerifyFrozenAgain.'
    }

    'VerifyFrozenAgain' {
        Assert-OtherBoot 'SetNextFrozen' | Out-Null
        $entry = Get-VolumeEntry $device.InstanceId
        $passed = ($entry.State -eq 'protected') -and ($entry.SessionMode -eq 'frozen') -and ($entry.NextMode -eq 'frozen') -and (Test-Path $thawedMarker) -and
            ((Get-Hash $baseline) -eq (Get-RecordedBaselineHash))
        Add-Evidence 'VerifyFrozenAgain' $passed ([pscustomobject]@{ marker_survived = (Test-Path $thawedMarker); entry = $entry })
    }

    'ThawRestarts' {
        Assert-LayoutIsActive
        $entry = Get-VolumeEntry $device.InstanceId
        $answer = Set-NextState $device.InstanceId 3 $Count
        $passed = ($answer.NextMode -eq 'thawed_restarts') -and ($answer.ThawRestartsRemaining -eq $Count) -and ($answer.SessionMode -eq $entry.SessionMode)
        Add-Evidence 'ThawRestarts' $passed ([pscustomobject]@{ n = $Count; before = $entry; read_back = $answer })
        Write-Host "Restart the VM $($Count + 1) times, running the stage CountdownCheck after EACH restart (do not restart in between)."
    }

    'CountdownCheck' {
        $all = @(Read-Evidence)
        $startIndex = -1
        for ($i = 0; $i -lt $all.Count; $i++) { if ($all[$i].stage -eq 'ThawRestarts' -and $all[$i].passed) { $startIndex = $i } }
        if ($startIndex -lt 0) { throw 'Run the stage ThawRestarts first.' }
        $n = [int]$all[$startIndex].details.n
        $previousChecks = @($all | Select-Object -Skip ($startIndex + 1) | Where-Object { $_.stage -eq 'CountdownCheck' -and $_.passed })
        $k = $previousChecks.Count + 1
        if ($k -gt $n + 1) { throw "The countdown of $n restarts is over (checked $($previousChecks.Count) boots)." }
        $lastBoot = if ($previousChecks.Count -gt 0) { $previousChecks[-1].boot } else { $all[$startIndex].boot }
        if ($lastBoot -eq $currentBoot) { throw 'Restart the VM first (this boot session was already checked or is the one that set the countdown).' }
        $lastGeneration = if ($previousChecks.Count -gt 0) { [uint64]$previousChecks[-1].details.entry.Generation } else { [uint64]$all[$startIndex].details.read_back.Generation }

        $entry = Get-VolumeEntry $device.InstanceId
        if ($k -le $n) {
            $nextMode = if ($k -lt $n) { 'thawed_restarts' } else { 'frozen' }
            $passed = ($entry.State -eq 'pass_through') -and ($entry.SessionMode -eq 'thawed_counting') -and ($entry.NextMode -eq $nextMode) -and
                ($entry.ThawRestartsRemaining -eq ($n - $k))
        } else {
            $passed = ($entry.State -eq 'protected') -and ($entry.SessionMode -eq 'frozen') -and ($entry.NextMode -eq 'frozen') -and ($entry.ThawRestartsRemaining -eq 0)
        }
        $passed = $passed -and ($entry.Generation -eq $lastGeneration + 1)
        Add-Evidence 'CountdownCheck' $passed ([pscustomobject]@{ boot_after_command = $k; n = $n; entry = $entry })
        if ($k -le $n) { Write-Host 'Restart the VM and run CountdownCheck again.' }
    }

    'Exhaustion' {
        $before = Get-VolumeEntry $device.InstanceId
        if ($before.State -ne 'protected') {
            Add-Evidence 'Exhaustion' $false ([pscustomobject]@{ reason = "volume is $($before.State), not protected"; entry = $before })
        }
        $baselineBefore = Get-Hash $baseline
        $limitMb = [int][Math]::Max(64, [Math]::Ceiling($before.OverlayMaxBytes / 1MB) * 3)
        $failed = $false
        $failure = ''
        $writtenMb = 0
        $stream = $null
        try {
            $stream = New-Object IO.FileStream($exhaustFile, 'Create', 'Write', 'None', 4096, 'WriteThrough')
            $chunk = New-Object byte[] (1MB)
            [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($chunk)
            for ($i = 0; $i -lt $limitMb; $i++) {
                $stream.Write($chunk, 0, $chunk.Length)
                $stream.Flush($true)
                $writtenMb++
            }
        } catch {
            $failed = $true
            $failure = $_.Exception.Message
        } finally {
            if ($stream) { try { $stream.Dispose() } catch { if (-not $failed) { $failed = $true; $failure = $_.Exception.Message } } }
        }
        $after = Test-Entry $device.InstanceId
        $baselineAfter = $null
        try { $baselineAfter = Get-Hash $baseline } catch { }
        $passed = $failed -and $after -and ($after.WritesFailed -gt $before.WritesFailed) -and ($after.Level -eq 'exhausted') -and ($baselineAfter -eq $baselineBefore) -and
            ($after.State -eq 'protected')
        Add-Evidence 'Exhaustion' $passed ([pscustomobject]@{
            write_failed = $failed; message = $failure; written_mb_before_failure = $writtenMb; limit_mb = $limitMb
            baseline_intact = ($baselineAfter -eq $baselineBefore); entry = $after
        })
        Write-Host 'Restart the VM, then run the stage VerifyExhaustionRestored.'
    }

    'VerifyExhaustionRestored' {
        Assert-OtherBoot 'Exhaustion' | Out-Null
        $entry = Get-VolumeEntry $device.InstanceId
        $passed = ((Get-Hash $baseline) -eq (Get-RecordedBaselineHash)) -and (-not (Test-Path $exhaustFile)) -and ($entry.State -eq 'protected') -and ($entry.Level -eq 'normal')
        Add-Evidence 'VerifyExhaustionRestored' $passed ([pscustomobject]@{ exhaust_file_present = (Test-Path $exhaustFile); entry = $entry })
    }

    'Cleanup' {
        $entry = Test-Entry $device.InstanceId
        if ($entry -and $entry.LayoutPresent -and -not $entry.LayoutInvalid -and -not (Get-PrepareInThisBoot)) {
            $answer = Set-NextState $device.InstanceId 2
            Write-Host "Next boot is thawed (read back: $($answer.NextMode))."
        }
        Remove-ItemProperty -Path $script:DmsfzLayoutKey -Name $device.InstanceId -ErrorAction SilentlyContinue
        Remove-ItemProperty -Path $script:DmsfzVolumesKey -Name $device.InstanceId -ErrorAction SilentlyContinue
        Write-Host 'The layout value is removed (this is a secondary volume: a frozen system volume would revert this registry change at restart).'
        Write-Host 'Restart the VM, then run CleanupFiles, then Remove-TestFilter.ps1.'
    }

    'CleanupFiles' {
        $entry = Test-Entry $device.InstanceId
        if ($entry -and $entry.State -eq 'protected') {
            throw 'The volume is frozen in this session: deleting files would be reverted. Run Cleanup and restart first.'
        }
        if (Test-Path $area) { & attrib.exe -h -s $area | Out-Null; Remove-Item -Recurse -Force $area }
        Remove-Item $baseline, $sessionFile, $thawedMarker, $exhaustFile -ErrorAction SilentlyContinue
        Write-Host 'Test files removed.'
    }
}
