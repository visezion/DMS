using System.Buffers.Binary;
using System.Text;

namespace Dms.Freeze.Core.Providers.Vhdx;

/// <summary>
/// Virtual disk provider subtype as <c>GET_VIRTUAL_DISK_INFO_PROVIDER_SUBTYPE</c> reports it
/// (<c>2</c> fixed, <c>3</c> dynamic, <c>4</c> differencing).
/// </summary>
public static class VirtualDiskSubtype
{
    public const uint Fixed = 2;
    public const uint Dynamic = 3;
    public const uint Differencing = 4;
}

/// <summary>
/// What <c>GetVirtualDiskInformation</c> says about a differencing disk's parent. Tri-state like every readback in the engine: a member is
/// <c>null</c> when that section could not be read (the reason is in <see cref="Errors"/>), never defaulted.
/// </summary>
public sealed record VirtualDiskParentInfo(
    bool? IsDifferencing,
    bool? ParentResolved,
    IReadOnlyList<string> ParentPaths,
    Guid? ParentIdentifier,
    uint? ParentTimestamp,
    IReadOnlyList<string> Errors)
{
    /// <summary>Nothing could be read.</summary>
    public static VirtualDiskParentInfo Unknown(string error) => new(null, null, Array.Empty<string>(), null, null, [error]);
}

/// <summary>The identifiers of a virtual disk (<c>GET_VIRTUAL_DISK_INFO_IDENTIFIER</c> and the provider subtype).</summary>
public sealed record VirtualDiskIdentifiers(Guid? Identifier, uint? ProviderSubtype, IReadOnlyList<string> Errors)
{
    public bool? IsDifferencing => ProviderSubtype is null ? null : ProviderSubtype == VirtualDiskSubtype.Differencing;

    public static VirtualDiskIdentifiers Unknown(string error) => new(null, null, [error]);
}

/// <summary>
/// The differencing disk half of the VirtDisk wrapper (<see cref="Native.WindowsVirtualDiskService"/> implements it next to
/// <see cref="Native.IVirtualDiskService"/>): create a child of a parent VHDX and read the parent linkage back. Implementations never throw for
/// an expected failure; the real one is only exercised on the lab VM, tests use <c>FakeDifferencingDiskService</c> and the pure encoders.
/// </summary>
public interface IDifferencingDiskService
{
    /// <summary>
    /// Creates <paramref name="childPath"/> as a differencing VHDX of <paramref name="parentPath"/> (the child never overwrites an existing file).
    /// Returns an error text, or <c>null</c> on success.
    /// </summary>
    string? CreateDifferencing(string childPath, string parentPath);

    /// <summary>Parent locator, parent identifier and parent timestamp of a differencing disk (read-only open; nothing is attached).</summary>
    VirtualDiskParentInfo GetParentInfo(string path);

    /// <summary>Unique identifier and provider subtype of any VHDX (read-only open).</summary>
    VirtualDiskIdentifiers GetIdentifiers(string path);
}

/// <summary>
/// Pure encoders and decoders for the VirtDisk structures the differencing calls use (documented x64 layouts), kept free of P/Invoke so they are
/// unit-tested. <c>GET_VIRTUAL_DISK_INFO</c> is <c>Version</c> (4 bytes) at 0 and a union at 8.
/// </summary>
public static class VirtDiskInfoCodec
{
    // GET_VIRTUAL_DISK_INFO_VERSION values.
    public const uint InfoIdentifier = 2;
    public const uint InfoParentLocation = 3;
    public const uint InfoParentIdentifier = 4;
    public const uint InfoParentTimestamp = 5;
    public const uint InfoProviderSubtype = 7;

    public const int UnionOffset = 8;

    /// <summary>The request buffer for <c>GetVirtualDiskInformation</c>: <paramref name="size"/> bytes with <c>Version</c> set.</summary>
    public static byte[] InfoRequest(uint version, int size)
    {
        if (size < UnionOffset + 4)
        {
            throw new ArgumentOutOfRangeException(nameof(size));
        }

        var buffer = new byte[size];
        BinaryPrimitives.WriteUInt32LittleEndian(buffer, version);
        return buffer;
    }

    /// <summary>A GUID member of the union (<c>Identifier</c>, <c>ParentIdentifier</c>) at offset 8; <c>null</c> when the buffer is too short.</summary>
    public static Guid? DecodeGuid(ReadOnlySpan<byte> buffer) =>
        buffer.Length >= UnionOffset + 16 ? new Guid(buffer.Slice(UnionOffset, 16)) : null;

    /// <summary>A ULONG member of the union (<c>ParentTimestamp</c>, <c>ProviderSubtype</c>) at offset 8.</summary>
    public static uint? DecodeUInt32(ReadOnlySpan<byte> buffer) =>
        buffer.Length >= UnionOffset + 4 ? BinaryPrimitives.ReadUInt32LittleEndian(buffer.Slice(UnionOffset, 4)) : null;

    /// <summary>
    /// <c>ParentLocation</c>: <c>BOOL ParentResolved</c> at 8, then a double NUL terminated list of UTF-16 paths at 12. When the parent was
    /// resolved the list holds that one path; otherwise it holds the candidate locations the disk records.
    /// </summary>
    public static (bool Resolved, IReadOnlyList<string> Paths)? DecodeParentLocation(ReadOnlySpan<byte> buffer, int usedBytes)
    {
        const int ListOffset = UnionOffset + 4;
        int end = Math.Min(buffer.Length, usedBytes > 0 ? usedBytes : buffer.Length);
        if (end < ListOffset)
        {
            return null;
        }

        bool resolved = BinaryPrimitives.ReadUInt32LittleEndian(buffer.Slice(UnionOffset, 4)) != 0;
        var paths = new List<string>();
        var current = new StringBuilder();
        for (int i = ListOffset; i + 1 < end; i += 2)
        {
            char c = (char)BinaryPrimitives.ReadUInt16LittleEndian(buffer.Slice(i, 2));
            if (c == '\0')
            {
                if (current.Length == 0)
                {
                    break; // the second NUL ends the list
                }

                paths.Add(current.ToString());
                current.Clear();
            }
            else
            {
                current.Append(c);
            }
        }

        if (current.Length > 0)
        {
            paths.Add(current.ToString()); // a buffer that ends without its terminator
        }

        return (resolved, paths);
    }
}
