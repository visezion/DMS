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
    ulong ReadsServed);

/// <summary>
/// The user mode side of freeze/driver/include/DmsFreezeFltIoctl.h: constants and an exact, hand written decoder for the two output
/// structures (x64 layout, 8 byte alignment of the 64 bit members). The sizes are pinned by tests and by <c>C_ASSERT</c>s in the driver.
/// </summary>
public static class NativeDriverProtocol
{
    public const string DeviceUserName = @"\\.\DmsFreezeFlt";

    public const uint ProtocolVersion = 2;
    public const uint CapPassThroughOnly = 0x1;
    public const uint CapRamOverlay = 0x2;

    /// <summary>CTL_CODE(0x8F5A, 0x800, METHOD_BUFFERED, FILE_READ_ACCESS).</summary>
    public const uint IoctlGetStatus = 0x8F5A6000;

    /// <summary>CTL_CODE(0x8F5A, 0x801, METHOD_BUFFERED, FILE_READ_ACCESS).</summary>
    public const uint IoctlGetVolumes = 0x8F5A6004;

    public const int DriverVersionChars = 32;
    public const int InstanceIdChars = 200;
    public const int MaxVolumes = 16;

    /// <summary>sizeof(DMSFZ_DRIVER_STATUS): five 32 bit members, 4 bytes of padding, three 64 bit members, 32 wide characters.</summary>
    public const int DriverStatusSize = 112;

    /// <summary>sizeof(DMSFZ_VOLUME_STATUS): 200 wide characters, four 32 bit members, six 64 bit members.</summary>
    public const int VolumeStatusSize = 464;

    /// <summary>sizeof(DMSFZ_VOLUME_LIST): StructSize, Count, then <see cref="MaxVolumes"/> volume entries.</summary>
    public const int VolumeListSize = 8 + MaxVolumes * VolumeStatusSize;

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
    /// Decodes a <c>DMSFZ_VOLUME_LIST</c>; <c>null</c> when the buffer is too short, <c>StructSize</c> does not match or <c>Count</c> is out
    /// of range. Only <c>Count</c> entries are returned.
    /// </summary>
    public static IReadOnlyList<NativeVolumeStatus>? ParseVolumeList(ReadOnlySpan<byte> buffer)
    {
        if (buffer.Length < VolumeListSize)
        {
            return null;
        }

        uint structSize = BinaryPrimitives.ReadUInt32LittleEndian(buffer);
        uint count = BinaryPrimitives.ReadUInt32LittleEndian(buffer[4..]);
        if (structSize != VolumeListSize || count > MaxVolumes)
        {
            return null;
        }

        var list = new List<NativeVolumeStatus>((int)count);
        for (int i = 0; i < count; i++)
        {
            ReadOnlySpan<byte> entry = buffer.Slice(8 + i * VolumeStatusSize, VolumeStatusSize);
            list.Add(new NativeVolumeStatus(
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
                BinaryPrimitives.ReadUInt64LittleEndian(entry[456..])));
        }

        return list;
    }

    /// <summary>A NUL-terminated UTF-16LE string in a fixed size field.</summary>
    private static string ReadWide(ReadOnlySpan<byte> field)
    {
        string text = Encoding.Unicode.GetString(field);
        int nul = text.IndexOf('\0', StringComparison.Ordinal);
        return nul >= 0 ? text[..nul] : text;
    }
}
