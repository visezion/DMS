using System.Buffers.Binary;
using System.Text;

namespace Dms.Freeze.Core.Providers.Native;

/// <summary>State of one filtered volume in this session (<c>DMSFZ_VOLUME_*</c> in DmsFreezeFltIoctl.h).</summary>
public enum NativeVolumeState : uint
{
    PassThrough = 0,
    Protected = 1,
    ProtectionFailed = 2,
}

/// <summary>Overlay usage level (<c>DMSFZ_OVERLAY_*</c>).</summary>
public enum NativeOverlayLevel : uint
{
    Normal = 0,
    Warning = 1,
    Critical = 2,
    Exhausted = 3,
}

/// <summary>Parsed <c>DMSFZ_DRIVER_STATUS</c>.</summary>
public sealed record NativeDriverStatus(
    uint StructSize,
    uint ProtocolVersion,
    uint Capabilities,
    uint AttachedVolumes,
    uint AttachFailures,
    ulong ReadsPassed,
    ulong WritesPassed,
    ulong OtherRequestsPassed,
    string DriverVersion)
{
    /// <summary>True when the driver reports the RAM overlay capability (<c>DMSFZ_CAP_RAM_OVERLAY</c>).</summary>
    public bool HasRamOverlay => (Capabilities & NativeDriverProtocol.CapRamOverlay) != 0;

    public bool Has(uint capability) => (Capabilities & capability) != 0;
}

/// <summary>Parsed <c>DMSFZ_VOLUME_STATUS</c>.</summary>
public sealed record NativeVolumeStatus(
    string InstanceId,
    uint State,
    uint Level,
    int LastError,
    uint SectorSize,
    ulong VolumeBytes,
    ulong OverlayMaxBytes,
    ulong OverlayUsedBytes,
    ulong WritesRedirected,
    ulong WritesFailed,
    ulong ReadsServed)
{
    /// <summary>True when the entry was decoded from a 512 byte protocol 3 structure (the members below are meaningful).</summary>
    public bool Protocol3 { get; init; }

    /// <summary>0 none, 1 RAM, 2 disk.</summary>
    public uint OverlayType { get; init; }

    /// <summary><c>DMSFZ_VOLFLAG_*</c>: 0x1 system volume, 0x2 boot volume, 0x4 layout present, 0x8 overlay encrypted, 0x10 layout invalid, 0x20 control block fail-safe default used.</summary>
    public uint Flags { get; init; }

    /// <summary>0 not configured, 1 frozen, 2 thawed, 3 thawed (counting restarts).</summary>
    public uint SessionMode { get; init; }

    /// <summary>The control block now (what the next boot will do): 1 frozen, 2 thawed, 3 thawed for N restarts; 0 unknown.</summary>
    public uint NextMode { get; init; }

    public uint ThawRestartsRemaining { get; init; }

    /// <summary>0 ok, 1 fail-safe default, 2 read error, 3 no layout.</summary>
    public uint ControlStatus { get; init; }

    public ulong Generation { get; init; }

    public ulong PassThroughBytes { get; init; }

    public ulong PassThroughWrites { get; init; }

    public bool IsSystemVolume => (Flags & NativeDriverProtocol.VolFlagSystemVolume) != 0;

    public bool LayoutPresent => (Flags & NativeDriverProtocol.VolFlagLayoutPresent) != 0;

    public bool LayoutInvalid => (Flags & NativeDriverProtocol.VolFlagLayoutInvalid) != 0;

    public bool OverlayEncrypted => (Flags & NativeDriverProtocol.VolFlagOverlayEncrypted) != 0;

    /// <summary>True when the driver runs this volume from a valid layout (the control block is the source of the mode).</summary>
    public bool HasControlBlock => Protocol3 && LayoutPresent && !LayoutInvalid;
}

/// <summary>The input of <c>IOCTL_DMSFZ_SET_NEXT_STATE</c>.</summary>
public sealed record NativeNextState(string InstanceId, uint Mode, uint ThawRestarts, uint Flags);

/// <summary>
/// The user mode side of freeze/driver/include/DmsFreezeFltIoctl.h: constants and an exact, hand written decoder for the two output
/// structures (x64 layout, 8 byte alignment of the 64 bit members). The sizes are pinned by tests and by <c>C_ASSERT</c>s in the driver.
/// </summary>
public static class NativeDriverProtocol
{
    public const string DeviceUserName = @"\\.\DmsFreezeFlt";

    /// <summary>The protocol this engine speaks. 3: layout, control block, disk overlay (PHASE6_DESIGN.md section 7).</summary>
    public const uint ProtocolVersion = 3;

    /// <summary>The oldest protocol the engine still accepts: a protocol 2 driver protects secondary volumes with a RAM overlay (legacy <c>Volumes</c> values) and nothing else.</summary>
    public const uint MinProtocolVersion = 2;

    public const uint CapPassThroughOnly = 0x1;
    public const uint CapRamOverlay = 0x2;
    public const uint CapDiskOverlay = 0x4;
    public const uint CapSystemVolume = 0x8;
    public const uint CapPassThroughRanges = 0x10;
    public const uint CapControlBlock = 0x20;
    public const uint CapOverlayEncryption = 0x40;

    /// <summary>What a driver needs for a volume with a layout (system volume or not): pass-through extents and the control block.</summary>
    public const uint CapsForLayout = CapPassThroughRanges | CapControlBlock;

    public const uint VolFlagSystemVolume = 0x1;
    public const uint VolFlagBootVolume = 0x2;
    public const uint VolFlagLayoutPresent = 0x4;
    public const uint VolFlagOverlayEncrypted = 0x8;
    public const uint VolFlagLayoutInvalid = 0x10;
    public const uint VolFlagControlFailSafe = 0x20;

    /// <summary>CTL_CODE(0x8F5A, 0x800, METHOD_BUFFERED, FILE_READ_ACCESS).</summary>
    public const uint IoctlGetStatus = 0x8F5A6000;

    /// <summary>CTL_CODE(0x8F5A, 0x801, METHOD_BUFFERED, FILE_READ_ACCESS).</summary>
    public const uint IoctlGetVolumes = 0x8F5A6004;

    /// <summary>CTL_CODE(0x8F5A, 0x810, METHOD_BUFFERED, FILE_WRITE_ACCESS): commits the next boot's mode in a volume's control block.</summary>
    public const uint IoctlSetNextState = 0x8F5AA040;

    public const int DriverVersionChars = 32;
    public const int InstanceIdChars = 200;
    public const int MaxVolumes = 16;

    /// <summary>sizeof(DMSFZ_DRIVER_STATUS): five 32 bit members, 4 bytes of padding, three 64 bit members, 32 wide characters.</summary>
    public const int DriverStatusSize = 112;

    /// <summary>sizeof(DMSFZ_VOLUME_STATUS) of protocol 2: 200 wide characters, four 32 bit members, six 64 bit members.</summary>
    public const int VolumeStatusSizeV2 = 464;

    /// <summary>sizeof(DMSFZ_VOLUME_STATUS) of protocol 3: the protocol 2 fields, then six 32 bit members and three 64 bit members.</summary>
    public const int VolumeStatusSize = 512;

    /// <summary>sizeof(DMSFZ_VOLUME_LIST) of protocol 2.</summary>
    public const int VolumeListSizeV2 = 8 + MaxVolumes * VolumeStatusSizeV2;

    /// <summary>sizeof(DMSFZ_VOLUME_LIST): StructSize, Count, then <see cref="MaxVolumes"/> volume entries (8200 bytes).</summary>
    public const int VolumeListSize = 8 + MaxVolumes * VolumeStatusSize;

    /// <summary>sizeof(DMSFZ_SET_NEXT_STATE): StructSize, Mode, ThawRestarts, Flags, then wchar InstanceId[200].</summary>
    public const int SetNextStateSize = 16 + InstanceIdChars * 2;

    /// <summary>Decodes a <c>DMSFZ_DRIVER_STATUS</c>; <c>null</c> when the buffer is too short or <c>StructSize</c> does not match.</summary>
    public static NativeDriverStatus? ParseStatus(ReadOnlySpan<byte> buffer)
    {
        if (buffer.Length < DriverStatusSize)
        {
            return null;
        }

        uint structSize = BinaryPrimitives.ReadUInt32LittleEndian(buffer);
        if (structSize != DriverStatusSize)
        {
            return null;
        }

        return new NativeDriverStatus(
            structSize,
            BinaryPrimitives.ReadUInt32LittleEndian(buffer[4..]),
            BinaryPrimitives.ReadUInt32LittleEndian(buffer[8..]),
            BinaryPrimitives.ReadUInt32LittleEndian(buffer[12..]),
            BinaryPrimitives.ReadUInt32LittleEndian(buffer[16..]),
            BinaryPrimitives.ReadUInt64LittleEndian(buffer[24..]),
            BinaryPrimitives.ReadUInt64LittleEndian(buffer[32..]),
            BinaryPrimitives.ReadUInt64LittleEndian(buffer[40..]),
            ReadWide(buffer.Slice(48, DriverVersionChars * 2)));
    }

    /// <summary>
    /// Decodes a <c>DMSFZ_VOLUME_LIST</c> of protocol 2 (464 byte entries) or protocol 3 (512 byte entries, told apart by <c>StructSize</c>);
    /// <c>null</c> when the buffer is too short, <c>StructSize</c> is neither or <c>Count</c> is out of range. Only <c>Count</c> entries are returned.
    /// </summary>
    public static IReadOnlyList<NativeVolumeStatus>? ParseVolumeList(ReadOnlySpan<byte> buffer)
    {
        if (buffer.Length < 8)
        {
            return null;
        }

        uint structSize = BinaryPrimitives.ReadUInt32LittleEndian(buffer);
        uint count = BinaryPrimitives.ReadUInt32LittleEndian(buffer[4..]);
        int entrySize = structSize == VolumeListSize ? VolumeStatusSize : structSize == VolumeListSizeV2 ? VolumeStatusSizeV2 : 0;
        if (entrySize == 0 || buffer.Length < structSize || count > MaxVolumes)
        {
            return null;
        }

        var list = new List<NativeVolumeStatus>((int)count);
        for (int i = 0; i < count; i++)
        {
            list.Add(ReadVolume(buffer.Slice(8 + i * entrySize, entrySize)));
        }

        return list;
    }

    /// <summary>Decodes one <c>DMSFZ_VOLUME_STATUS</c> of protocol 3 (the output of <c>IOCTL_DMSFZ_SET_NEXT_STATE</c>); <c>null</c> when the buffer is too short.</summary>
    public static NativeVolumeStatus? ParseVolumeStatus(ReadOnlySpan<byte> buffer) =>
        buffer.Length < VolumeStatusSize ? null : ReadVolume(buffer[..VolumeStatusSize]);

    private static NativeVolumeStatus ReadVolume(ReadOnlySpan<byte> entry)
    {
        var volume = new NativeVolumeStatus(
            ReadWide(entry[..(InstanceIdChars * 2)]),
            BinaryPrimitives.ReadUInt32LittleEndian(entry[400..]),
            BinaryPrimitives.ReadUInt32LittleEndian(entry[404..]),
            BinaryPrimitives.ReadInt32LittleEndian(entry[408..]),
            BinaryPrimitives.ReadUInt32LittleEndian(entry[412..]),
            BinaryPrimitives.ReadUInt64LittleEndian(entry[416..]),
            BinaryPrimitives.ReadUInt64LittleEndian(entry[424..]),
            BinaryPrimitives.ReadUInt64LittleEndian(entry[432..]),
            BinaryPrimitives.ReadUInt64LittleEndian(entry[440..]),
            BinaryPrimitives.ReadUInt64LittleEndian(entry[448..]),
            BinaryPrimitives.ReadUInt64LittleEndian(entry[456..]));
        if (entry.Length < VolumeStatusSize)
        {
            return volume;
        }

        return volume with
        {
            Protocol3 = true,
            OverlayType = BinaryPrimitives.ReadUInt32LittleEndian(entry[464..]),
            Flags = BinaryPrimitives.ReadUInt32LittleEndian(entry[468..]),
            SessionMode = BinaryPrimitives.ReadUInt32LittleEndian(entry[472..]),
            NextMode = BinaryPrimitives.ReadUInt32LittleEndian(entry[476..]),
            ThawRestartsRemaining = BinaryPrimitives.ReadUInt32LittleEndian(entry[480..]),
            ControlStatus = BinaryPrimitives.ReadUInt32LittleEndian(entry[484..]),
            Generation = BinaryPrimitives.ReadUInt64LittleEndian(entry[488..]),
            PassThroughBytes = BinaryPrimitives.ReadUInt64LittleEndian(entry[496..]),
            PassThroughWrites = BinaryPrimitives.ReadUInt64LittleEndian(entry[504..]),
        };
    }

    /// <summary>Builds the 416 byte input of <c>IOCTL_DMSFZ_SET_NEXT_STATE</c>.</summary>
    public static byte[] BuildSetNextState(NativeNextState request)
    {
        if (request.InstanceId.Length is 0 or >= InstanceIdChars)
        {
            throw new ArgumentException($"the instance id must be 1 to {InstanceIdChars - 1} characters", nameof(request));
        }

        var buffer = new byte[SetNextStateSize];
        BinaryPrimitives.WriteUInt32LittleEndian(buffer.AsSpan(0), SetNextStateSize);
        BinaryPrimitives.WriteUInt32LittleEndian(buffer.AsSpan(4), request.Mode);
        BinaryPrimitives.WriteUInt32LittleEndian(buffer.AsSpan(8), request.ThawRestarts);
        BinaryPrimitives.WriteUInt32LittleEndian(buffer.AsSpan(12), request.Flags);
        Encoding.Unicode.GetBytes(request.InstanceId).CopyTo(buffer, 16);
        return buffer;
    }

    /// <summary>A NUL-terminated UTF-16LE string in a fixed size field.</summary>
    private static string ReadWide(ReadOnlySpan<byte> field)
    {
        string text = Encoding.Unicode.GetString(field);
        int nul = text.IndexOf('\0', StringComparison.Ordinal);
        return nul >= 0 ? text[..nul] : text;
    }
}
