<#
    Helpers for the protocol 3 lab tests (Test-Protocol3.ps1). Dot-source it AFTER DmsFreezeFltTestVm.ps1; it does nothing by itself.
    Windows PowerShell 5.1 compatible (the VM's shell): no ternary operator, C# 5 in Add-Type, arrays serialised one item at a time.

    Everything here is for a DISPOSABLE TEST VM only (the caller runs Assert-DmsfzTestVm).
#>

Set-StrictMode -Version Latest

# CTL_CODE(0x8F5A, 0x801, ..., FILE_READ_ACCESS) and CTL_CODE(0x8F5A, 0x810, METHOD_BUFFERED, FILE_WRITE_ACCESS), include\DmsFreezeFltIoctl.h.
$script:DmsfzIoctlGetVolumes = [Convert]::ToUInt32('8F5A6004', 16)
$script:DmsfzIoctlSetNextState = [Convert]::ToUInt32('8F5AA040', 16)
$script:DmsfzGenericReadWrite = [Convert]::ToUInt32('C0000000', 16)
$script:DmsfzVolumeEntrySize = 512
$script:DmsfzVolumeListSize = 8 + 16 * $script:DmsfzVolumeEntrySize
$script:DmsfzSetNextStateSize = 416
$script:DmsfzParametersKey = 'HKLM:\SYSTEM\CurrentControlSet\Services\DmsFreezeFlt\Parameters'
$script:DmsfzLayoutKey = "$script:DmsfzParametersKey\Layout"
$script:DmsfzVolumesKey = "$script:DmsfzParametersKey\Volumes"
$script:Protocol3Evidence = Join-Path $script:DmsfzStateDir 'protocol3-test.json'

$script:StateNames = @{ 0 = 'pass_through'; 1 = 'protected'; 2 = 'protection_failed' }
$script:LevelNames = @{ 0 = 'normal'; 1 = 'warning'; 2 = 'critical'; 3 = 'exhausted' }
$script:OverlayTypeNames = @{ 0 = 'none'; 1 = 'ram'; 2 = 'disk' }
$script:SessionNames = @{ 0 = 'not_configured'; 1 = 'frozen'; 2 = 'thawed'; 3 = 'thawed_counting' }
$script:ModeNames = @{ 0 = 'none'; 1 = 'frozen'; 2 = 'thawed'; 3 = 'thawed_restarts' }
$script:ControlNames = @{ 0 = 'ok'; 1 = 'fail_safe_default'; 2 = 'read_error'; 3 = 'no_layout' }

if (-not ('Dmsfz.P3' -as [type])) {
    Add-Type -Namespace Dmsfz -Name P3 -MemberDefinition @'
[DllImport("kernel32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
public static extern Microsoft.Win32.SafeHandles.SafeFileHandle CreateFileW(string name, uint access, uint share, IntPtr security, uint disposition, uint flags, IntPtr template);

[DllImport("kernel32.dll", SetLastError = true)]
public static extern bool DeviceIoControl(Microsoft.Win32.SafeHandles.SafeFileHandle device, uint code, byte[] inBuffer, uint inSize, byte[] outBuffer, uint outSize, out uint returned, IntPtr overlapped);

[DllImport("kernel32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
public static extern bool GetDiskFreeSpaceW(string root, out uint sectorsPerCluster, out uint bytesPerSector, out uint freeClusters, out uint totalClusters);

private static uint[] crcTable;

// CRC32C (Castagnoli, reflected 0x82F63B78), the storage engine's dmsfz_crc32c.
public static uint Crc32c(byte[] data, int offset, int count)
{
    if (crcTable == null)
    {
        uint[] table = new uint[256];
        for (uint i = 0; i < 256; i++)
        {
            uint c = i;
            for (int k = 0; k < 8; k++)
            {
                c = ((c & 1) != 0) ? (0x82F63B78u ^ (c >> 1)) : (c >> 1);
            }
            table[i] = c;
        }
        crcTable = table;
    }
    uint crc = 0xFFFFFFFFu;
    for (int n = 0; n < count; n++)
    {
        crc = crcTable[(crc ^ data[offset + n]) & 0xFF] ^ (crc >> 8);
    }
    return crc ^ 0xFFFFFFFFu;
}

// FSCTL_GET_RETRIEVAL_POINTERS: returns {lcn, clusters} pairs, flattened, for the whole file; null when the file has a hole (sparse)
// or the call failed (errorCode says why).
public static long[] GetExtents(string path, out int errorCode)
{
    errorCode = 0;
    Microsoft.Win32.SafeHandles.SafeFileHandle handle = CreateFileW(path, 0x80u, 7u, IntPtr.Zero, 3u, 0u, IntPtr.Zero);
    if (handle.IsInvalid)
    {
        errorCode = Marshal.GetLastWin32Error();
        return null;
    }
    try
    {
        System.Collections.Generic.List<long> result = new System.Collections.Generic.List<long>();
        long startVcn = 0;
        while (true)
        {
            byte[] input = BitConverter.GetBytes(startVcn);
            byte[] output = new byte[65536];
            uint returned;
            bool ok = DeviceIoControl(handle, 0x90073u, input, 8u, output, (uint)output.Length, out returned, IntPtr.Zero);
            int error = ok ? 0 : Marshal.GetLastWin32Error();
            if (!ok && error != 234)
            {
                errorCode = error;
                return null;
            }
            int count = (int)BitConverter.ToUInt32(output, 0);
            long previous = BitConverter.ToInt64(output, 8);
            for (int i = 0; i < count; i++)
            {
                long nextVcn = BitConverter.ToInt64(output, 16 + i * 16);
                long lcn = BitConverter.ToInt64(output, 24 + i * 16);
                if (lcn < 0)
                {
                    errorCode = -1;
                    return null;
                }
                result.Add(lcn);
                result.Add(nextVcn - previous);
                previous = nextVcn;
            }
            if (ok)
            {
                break;
            }
            startVcn = previous;
        }
        return result.ToArray();
    }
    finally
    {
        handle.Dispose();
    }
}
'@
}

function Get-VolumeEntries {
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
            throw "DMSFZ_VOLUME_LIST is $structSize bytes, this script expects $($script:DmsfzVolumeListSize): protocol mismatch (is the protocol 3 driver loaded?)"
        }
        $count = [BitConverter]::ToUInt32($buffer, 4)
        for ($i = 0; $i -lt $count; $i++) {
            ConvertFrom-VolumeEntry $buffer (8 + $i * $script:DmsfzVolumeEntrySize)
        }
    } finally {
        $handle.Dispose()
    }
}

function ConvertFrom-VolumeEntry([byte[]] $buffer, [int] $o) {
    $flags = [BitConverter]::ToUInt32($buffer, $o + 468)
    [pscustomobject]@{
        InstanceId = [Text.Encoding]::Unicode.GetString($buffer, $o, 400).TrimEnd([char]0)
        State = $script:StateNames[[int][BitConverter]::ToUInt32($buffer, $o + 400)]
        Level = $script:LevelNames[[int][BitConverter]::ToUInt32($buffer, $o + 404)]
        LastError = '0x{0:X8}' -f [BitConverter]::ToInt32($buffer, $o + 408)
        SectorSize = [BitConverter]::ToUInt32($buffer, $o + 412)
        VolumeBytes = [BitConverter]::ToUInt64($buffer, $o + 416)
        OverlayMaxBytes = [BitConverter]::ToUInt64($buffer, $o + 424)
        OverlayUsedBytes = [BitConverter]::ToUInt64($buffer, $o + 432)
        WritesRedirected = [BitConverter]::ToUInt64($buffer, $o + 440)
        WritesFailed = [BitConverter]::ToUInt64($buffer, $o + 448)
        ReadsServed = [BitConverter]::ToUInt64($buffer, $o + 456)
        OverlayType = $script:OverlayTypeNames[[int][BitConverter]::ToUInt32($buffer, $o + 464)]
        Flags = '0x{0:X}' -f $flags
        SystemVolume = (($flags -band 0x1) -ne 0)
        BootVolume = (($flags -band 0x2) -ne 0)
        LayoutPresent = (($flags -band 0x4) -ne 0)
        OverlayEncrypted = (($flags -band 0x8) -ne 0)
        LayoutInvalid = (($flags -band 0x10) -ne 0)
        ControlFailSafe = (($flags -band 0x20) -ne 0)
        DecisionPending = (($flags -band 0x40) -ne 0)
        ControlReadAFailed = (($flags -band 0x80) -ne 0)
        ControlReadBFailed = (($flags -band 0x100) -ne 0)
        ControlCommitFailed = (($flags -band 0x200) -ne 0)
        SessionMode = $script:SessionNames[[int][BitConverter]::ToUInt32($buffer, $o + 472)]
        NextMode = $script:ModeNames[[int][BitConverter]::ToUInt32($buffer, $o + 476)]
        ThawRestartsRemaining = [BitConverter]::ToUInt32($buffer, $o + 480)
        ControlStatus = $script:ControlNames[[int][BitConverter]::ToUInt32($buffer, $o + 484)]
        Generation = [BitConverter]::ToUInt64($buffer, $o + 488)
        PassThroughBytes = [BitConverter]::ToUInt64($buffer, $o + 496)
        PassThroughWrites = [BitConverter]::ToUInt64($buffer, $o + 504)
    }
}

function Get-VolumeEntry([string] $instanceId) {
    # Protocol 3.1: a layout volume decides frozen/thawed when it is online and answers I/O (its worker retries every second); wait for that.
    for ($attempt = 0; $attempt -lt 30; $attempt++) {
        $entry = @(Get-VolumeEntries) | Where-Object { $_.InstanceId -eq $instanceId } | Select-Object -First 1
        if (-not $entry -or -not $entry.DecisionPending) { break }
        Start-Sleep -Seconds 1
    }
    $entry = @(Get-VolumeEntries) | Where-Object { $_.InstanceId -eq $instanceId } | Select-Object -First 1
    if (-not $entry) {
        throw "The driver does not list ${instanceId}: the filter is not attached to this volume."
    }
    return $entry
}

# IOCTL_DMSFZ_SET_NEXT_STATE: mode 1 frozen, 2 thawed, 3 thawed for $restarts restarts. Returns the volume entry read back.
function Set-NextState([string] $instanceId, [int] $mode, [int] $restarts = 0, [int] $flags = 0) {
    $request = New-Object byte[] $script:DmsfzSetNextStateSize
    [BitConverter]::GetBytes([uint32]$script:DmsfzSetNextStateSize).CopyTo($request, 0)
    [BitConverter]::GetBytes([uint32]$mode).CopyTo($request, 4)
    [BitConverter]::GetBytes([uint32]$restarts).CopyTo($request, 8)
    [BitConverter]::GetBytes([uint32]$flags).CopyTo($request, 12)
    [Text.Encoding]::Unicode.GetBytes($instanceId).CopyTo($request, 16)

    $handle = [Dmsfz.P3]::CreateFileW('\\.\DmsFreezeFlt', $script:DmsfzGenericReadWrite, 3, [IntPtr]::Zero, 3, 0, [IntPtr]::Zero)
    if ($handle.IsInvalid) {
        throw "cannot open \\.\DmsFreezeFlt for writing (Win32 error $([Runtime.InteropServices.Marshal]::GetLastWin32Error()))"
    }
    try {
        $out = New-Object byte[] $script:DmsfzVolumeEntrySize
        $returned = [uint32]0
        if (-not [Dmsfz.P3]::DeviceIoControl($handle, $script:DmsfzIoctlSetNextState, $request, [uint32]$request.Length, $out, [uint32]$out.Length, [ref] $returned, [IntPtr]::Zero)) {
            throw "IOCTL_DMSFZ_SET_NEXT_STATE failed (Win32 error $([Runtime.InteropServices.Marshal]::GetLastWin32Error()))"
        }
        if ($returned -ne $script:DmsfzVolumeEntrySize) {
            throw "IOCTL_DMSFZ_SET_NEXT_STATE returned $returned bytes, expected $($script:DmsfzVolumeEntrySize)"
        }
        return ConvertFrom-VolumeEntry $out 0
    } finally {
        $handle.Dispose()
    }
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
    if (Test-Path $script:Protocol3Evidence) {
        return @(Expand-Evidence (Get-Content $script:Protocol3Evidence -Raw | ConvertFrom-Json))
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
        Set-Content -Path $script:Protocol3Evidence -Encoding UTF8
    Write-Host ("{0}: {1}" -f $stage, $(if ($passed) { 'PASS' } else { 'FAIL' }))
    $details | Format-List | Out-String | Write-Host
    if (-not $passed) {
        exit 1
    }
}

function Get-LastEvidence([string] $stage) {
    $item = @(Read-Evidence) | Where-Object { $_.stage -eq $stage -and $_.passed } | Select-Object -Last 1
    if (-not $item) {
        throw "Run the stage $stage first."
    }
    return $item
}

# A file of exactly $bytes bytes whose data has really been written (valid data length = size, never sparse), flushed to disk.
function New-FullFile([string] $path, [long] $bytes, [byte[]] $firstBytes, [switch] $Random) {
    $stream = [IO.File]::Open($path, 'Create', 'Write', 'None')
    try {
        $chunk = New-Object byte[] (1MB)
        $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
        $written = [long]0
        while ($written -lt $bytes) {
            $n = [int][Math]::Min($chunk.Length, $bytes - $written)
            if ($Random) { $rng.GetBytes($chunk) } else { [Array]::Clear($chunk, 0, $chunk.Length) }
            if ($written -eq 0 -and $firstBytes) { $firstBytes.CopyTo($chunk, 0) }
            $stream.Write($chunk, 0, $n)
            $written += $n
        }
        $stream.Flush($true)
    } finally {
        $stream.Dispose()
    }
}

function Get-ClusterSize([string] $letter) {
    $spc = [uint32]0; $bps = [uint32]0; $free = [uint32]0; $total = [uint32]0
    $rootPath = $letter.TrimEnd('\').TrimEnd(':') + ':\'   # accepts E, E: or E:\
    if (-not [Dmsfz.P3]::GetDiskFreeSpaceW($rootPath, [ref] $spc, [ref] $bps, [ref] $free, [ref] $total)) {
        throw "GetDiskFreeSpace failed for $letter"
    }
    return [pscustomobject]@{ Cluster = [long]$spc * [long]$bps; Sector = [long]$bps }
}

# The extents of a file as { offset; length } in bytes of the volume.
function Get-FileExtents([string] $path, [long] $clusterBytes) {
    $err = 0
    $pairs = [Dmsfz.P3]::GetExtents($path, [ref] $err)
    if ($null -eq $pairs) {
        throw "FSCTL_GET_RETRIEVAL_POINTERS failed for $path (error $err; -1 = the file has a hole)"
    }
    for ($i = 0; $i -lt $pairs.Length; $i += 2) {
        [pscustomobject]@{ offset = [long]($pairs[$i] * $clusterBytes); length = [long]($pairs[$i + 1] * $clusterBytes) }
    }
}

# The layout blob of freeze/docs/PHASE6_DESIGN.md section 3. $extents: objects with offset, length, kind (1 control, 2 overlay, 3 state, 4 space).
function New-LayoutBlob([int] $overlayType, [int] $overlayMb, [int] $flags, [int] $sectorSize, $extents) {
    $list = @($extents)
    $size = 32 + 24 * $list.Count + 4
    $blob = New-Object byte[] $size
    [BitConverter]::GetBytes([uint32]0x4C5A4644).CopyTo($blob, 0)
    [BitConverter]::GetBytes([uint32]1).CopyTo($blob, 4)
    [BitConverter]::GetBytes([uint32]32).CopyTo($blob, 8)
    [BitConverter]::GetBytes([uint32]$list.Count).CopyTo($blob, 12)
    [BitConverter]::GetBytes([uint32]$overlayType).CopyTo($blob, 16)
    [BitConverter]::GetBytes([uint32]$overlayMb).CopyTo($blob, 20)
    [BitConverter]::GetBytes([uint32]$flags).CopyTo($blob, 24)
    [BitConverter]::GetBytes([uint32]$sectorSize).CopyTo($blob, 28)
    for ($i = 0; $i -lt $list.Count; $i++) {
        $o = 32 + 24 * $i
        [BitConverter]::GetBytes([uint64]$list[$i].offset).CopyTo($blob, $o)
        [BitConverter]::GetBytes([uint64]$list[$i].length).CopyTo($blob, $o + 8)
        [BitConverter]::GetBytes([uint32]$list[$i].kind).CopyTo($blob, $o + 16)
    }
    [BitConverter]::GetBytes([Dmsfz.P3]::Crc32c($blob, 0, $size - 4)).CopyTo($blob, $size - 4)
    return , $blob
}

# The first record of a control block (storage-engine/include/dmsfz_ctl.h): slot A, sequence 1, generation 0, padded to 4096 bytes.
function New-ControlSlot([int] $mode, [int] $restarts = 0, [int] $flags = 0) {
    $slot = New-Object byte[] 4096
    [Text.Encoding]::ASCII.GetBytes('DMSFZCTL').CopyTo($slot, 0)
    [BitConverter]::GetBytes([uint32]1).CopyTo($slot, 0x08)
    [BitConverter]::GetBytes([uint32]64).CopyTo($slot, 0x0C)
    [BitConverter]::GetBytes([uint64]1).CopyTo($slot, 0x10)
    [BitConverter]::GetBytes([uint64]0).CopyTo($slot, 0x18)
    [BitConverter]::GetBytes([uint32]$mode).CopyTo($slot, 0x20)
    [BitConverter]::GetBytes([uint32]$restarts).CopyTo($slot, 0x24)
    [BitConverter]::GetBytes([uint32]$flags).CopyTo($slot, 0x28)
    [BitConverter]::GetBytes([Dmsfz.P3]::Crc32c($slot, 0, 0x3C)).CopyTo($slot, 0x3C)
    return , $slot
}
